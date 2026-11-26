<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\TcgPlayerTrendService;
use Illuminate\Console\Command;

class SyncTcgPlayerTrends extends Command
{
    protected $signature = 'tcgplayer:sync {--limit=500} {--range=3M}';
    protected $description = 'Sync and cache demand trend percentages for products';

    public function handle(TcgPlayerTrendService $service): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $range = (string) $this->option('range');

        $products = Product::query()->limit($limit)->get();
        $this->info("Syncing demand trends for up to {$products->count()} products ({$range})...");

        foreach ($products as $product) {
            $trend = $service->syncProductTrend($product, $range, 10080, true);
            $pct = $trend['percent'];
            $label = $pct > 0 ? "High (+{$pct}%)" : ($pct < 0 ? "Low ({$pct}%)" : "Steady (0%)");
            $this->line("- {$product->name}: {$label}");
        }

        $this->info('Done.');
        return self::SUCCESS;
    }
}