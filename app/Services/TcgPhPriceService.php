<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TcgPhPriceService
{
    public const STRATEGY_MEDIAN = 'median';
    public const STRATEGY_AVERAGE = 'average';
    public const STRATEGY_LOW_MID = 'low_mid';

    protected ?string $lastUrl = null;
    protected ?string $lastReason = null;

    /**
     * Optional overrides for set names that differ or need explicit codes.
     *
     * @var array<string, string>
     */
    protected array $setNameToCode = [
        'jurassic world collection' => 'rex',
        'jurassic world collection tokens' => 'rex',
        'bloomburrow' => 'blb',
        'final fantasy' => 'fin',
        'the lost caverns of ixalan' => 'lci',
        'the lord of the rings: tales of middle-earth' => 'ltr',
        'spider-man' => 'spm',
    ];

    public function getLastUrl(): ?string
    {
        return $this->lastUrl;
    }

    public function getLastReason(): ?string
    {
        return $this->lastReason;
    }

    public function cacheKeyFor(Product $product, string $strategy = self::STRATEGY_MEDIAN): string
    {
        $parts = [
            mb_strtolower(trim((string) $product->name)),
            mb_strtolower(trim((string) $product->card_set_category)),
            mb_strtolower(trim((string) $product->card_set_treatment)),
            mb_strtolower(trim((string) $product->search_keyword)),
            mb_strtolower(trim((string) $product->remarks)),
            mb_strtolower(trim($strategy)),
        ];

        return 'tcgph_card_v7_' . md5(implode('|', $parts));
    }

    public function getCachedPrice(Product $product, string $strategy = self::STRATEGY_MEDIAN): ?float
    {
        $cached = Cache::get($this->cacheKeyFor($product, $strategy));

        return is_numeric($cached) ? (float) $cached : null;
    }

    public function syncProductPrice(
        Product $product,
        string $strategy = self::STRATEGY_MEDIAN,
        int $cacheMinutes = 1440
    ): ?float {
        $this->lastUrl = null;
        $this->lastReason = null;

        $key = $this->cacheKeyFor($product, $strategy);
        $prices = $this->fetchListingPrices($product);

        if (empty($prices)) {
            Cache::forget($key);
            return null;
        }

        $price = $this->calculateBenchmark($prices, $strategy);
        if ($price !== null) {
            Cache::put($key, $price, now()->addMinutes($cacheMinutes));
        }

        return $price;
    }

    /**
     * @return float[]
     */
    public function fetchListingPrices(Product $product): array
    {
        $url = $this->buildCardUrl($product);
        $this->lastUrl = $url;

        if (! $url) {
            if (! $this->lastReason) {
                $this->lastReason = 'Could not resolve set code & collector number';
            }
            return [];
        }

        try {
            $response = Http::timeout(8)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-US,en;q=0.9',
                ])
                ->get($url);

            if (! $response->successful()) {
                $this->lastReason = 'TCGPH HTTP status ' . $response->status();
                return [];
            }

            $html = $response->body();
            if ($html === '') {
                $this->lastReason = 'Empty response body';
                return [];
            }

            // 1. Prefer structured JSON-LD Product offers if present
            $jsonLdPrices = $this->extractPricesFromJsonLd($html);
            if (! empty($jsonLdPrices)) {
                return $jsonLdPrices;
            }

            // 2. Fallback: extract PHP amounts from HTML, excluding UI filter "100" if other prices exist
            preg_match_all('/₱\s*([0-9]+(?:,[0-9]{3})*(?:\.[0-9]{1,2})?)/u', $html, $matches);
            if (empty($matches[1])) {
                $this->lastReason = 'No peso prices found in response HTML';
                return [];
            }

            $all = [];
            foreach ($matches[1] as $raw) {
                $val = (float) str_replace(',', '', $raw);
                if ($val > 0) {
                    $all[] = $val;
                }
            }

            $filtered = array_values(array_filter($all, fn (float $v) => $v !== 100.0));
            $result = ! empty($filtered) ? $filtered : $all;

            if (empty($result)) {
                $this->lastReason = 'Filtered prices empty';
            }

            return $result;
        } catch (\Throwable $e) {
            $this->lastReason = $e->getMessage();
            Log::warning('TCGPH fetchListingPrices failed', [
                'product_id' => $product->id,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Builds https://www.tcgph.com/cards/{set}/{number}/en/{finish}
     */
    public function buildCardUrl(Product $product): ?string
    {
        $set = null;
        $number = null;

        // 1. Check product fields first for explicit set code + collector number
        $combined = implode(' ', array_filter([
            $product->card_set_category,
            $product->search_keyword,
            $product->remarks,
            $product->name,
        ]));

        if (preg_match('/\b([a-z0-9]{2,5})\b.*?#?\s*0*([1-9][0-9]*[a-z]?)\b/i', $combined, $m)) {
            $set = strtolower($m[1]);
            $number = strtolower($m[2]);
        }

        // 2. Resolve via Scryfall if set or collector number is still missing
        if (! $set || ! $number) {
            $meta = $this->resolveCardMetaViaScryfall($product);
            if ($meta) {
                $set = $set ?: $meta['set'];
                $number = $number ?: $meta['collector_number'];
            }
        }

        if (! $set || ! $number) {
            return null;
        }

        $treatment = strtolower((string) $product->card_set_treatment . ' ' . (string) $product->name);
        $finish = (str_contains($treatment, 'foil') && ! str_contains($treatment, 'nonfoil')) ? 'f' : 'nf';

        return "https://www.tcgph.com/cards/{$set}/{$number}/en/{$finish}";
    }

    /**
     * Look up card set code and collector number via Scryfall (cached for 30 days).
     *
     * @return array{set: string, collector_number: string}|null
     */
    protected function resolveCardMetaViaScryfall(Product $product): ?array
    {
        // Strip trailing collector number in parentheses if present, e.g. "Spectacular Spider-Man (0237)"
        $cleanName = trim((string) preg_replace('/\s*\([^)]*\)\s*$/', '', (string) $product->name));
        if ($cleanName === '') {
            return null;
        }

        $rawSetCat = mb_strtolower(trim((string) $product->card_set_category));
        $mappedSet = $this->setNameToCode[$rawSetCat] ?? null;

        $cacheKey = 'scryfall_meta_' . md5($cleanName . '|' . $rawSetCat);

        return Cache::remember($cacheKey, now()->addDays(30), function () use ($cleanName, $rawSetCat, $mappedSet) {
            try {
                $query = ['fuzzy' => $cleanName];
                if ($mappedSet) {
                    $query['set'] = $mappedSet;
                }

                $response = Http::timeout(6)
                    ->withHeaders([
                        'User-Agent' => 'CollecticatInventory/1.0',
                        'Accept' => 'application/json',
                    ])
                    ->get('https://api.scryfall.com/cards/named', $query);

                // Retry without set filter if the mapped set didn't contain that exact printing
                if (! $response->successful() && $mappedSet) {
                    $response = Http::timeout(6)
                        ->withHeaders([
                            'User-Agent' => 'CollecticatInventory/1.0',
                            'Accept' => 'application/json',
                        ])
                        ->get('https://api.scryfall.com/cards/named', [
                            'fuzzy' => $cleanName,
                        ]);
                }

                if (! $response->successful()) {
                    return null;
                }

                $json = $response->json();
                $set = isset($json['set']) ? strtolower((string) $json['set']) : null;
                $number = isset($json['collector_number']) ? strtolower((string) $json['collector_number']) : null;

                // Honor explicit set mapping if provided (e.g., Jurassic World Collection -> rex)
                if ($mappedSet && $rawSetCat !== '') {
                    $set = $mappedSet;
                }

                if (! $set || ! $number) {
                    return null;
                }

                return [
                    'set' => $set,
                    'collector_number' => $number,
                ];
            } catch (\Throwable $e) {
                Log::warning('Scryfall card lookup failed', [
                    'card' => $cleanName,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }
        });
    }

    /**
     * Extract offer prices from <script type="application/ld+json"> Product blocks.
     *
     * @return float[]
     */
    protected function extractPricesFromJsonLd(string $html): array
    {
        if (! preg_match_all('/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $scripts)) {
            return [];
        }

        $prices = [];

        foreach ($scripts[1] ?? [] as $rawJson) {
            $decoded = json_decode(trim($rawJson), true);
            if (! is_array($decoded)) {
                continue;
            }

            $this->collectProductOfferPrices($decoded, $prices);
        }

        return array_values(array_filter($prices, fn (float $p) => $p > 0));
    }

    /**
     * @param  float[]  $prices
     */
    protected function collectProductOfferPrices(array $node, array &$prices): void
    {
        $type = $node['@type'] ?? null;
        $isProduct = $type === 'Product' || (is_array($type) && in_array('Product', $type, true));

        if ($isProduct && isset($node['offers'])) {
            $offers = $node['offers'];
            $offerList = array_is_list($offers) ? $offers : [$offers];

            foreach ($offerList as $offer) {
                if (! is_array($offer)) {
                    continue;
                }

                foreach (['price', 'lowPrice', 'highPrice'] as $key) {
                    if (isset($offer[$key]) && is_numeric($offer[$key]) && (float) $offer[$key] > 0) {
                        $prices[] = (float) $offer[$key];
                    }
                }
            }
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                $this->collectProductOfferPrices($child, $prices);
            }
        }
    }

    /**
     * @param  float[]  $prices
     */
    public function calculateBenchmark(array $prices, string $strategy = self::STRATEGY_MEDIAN): ?float
    {
        if (empty($prices)) {
            return null;
        }

        $clean = array_values(array_map('floatval', $prices));
        sort($clean);
        $count = count($clean);

        return match ($strategy) {
            self::STRATEGY_AVERAGE => round(array_sum($clean) / $count, 2),

            self::STRATEGY_LOW_MID => (function () use ($clean, $count) {
                $sliceSize = max(1, (int) ceil($count / 2));
                $lowerSlice = array_slice($clean, 0, $sliceSize);
                return round(array_sum($lowerSlice) / count($lowerSlice), 2);
            })(),

            default => (function () use ($clean, $count) {
                $mid = intdiv($count, 2);
                return $count % 2 === 0
                    ? round(($clean[$mid - 1] + $clean[$mid]) / 2, 2)
                    : round($clean[$mid], 2);
            })(),
        };
    }
}