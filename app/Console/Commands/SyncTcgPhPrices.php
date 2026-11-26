<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\TcgPhPriceService;
use Illuminate\Console\Command;

class SyncTcgPhPrices extends Command
{
    protected $signature = 'tcgph:sync {--limit=50}';
    protected $description = 'Fetch and cache recommended card prices from tcgph.com';

    public function handle(TcgPhPriceService $service): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $products = Product::query()->limit($limit)->get();

        $this->info("Syncing up to {$products->count()} products from tcgph.com...");

        foreach ($products as $product) {
            $price = $service->syncProductPrice($product);
            $this->line("- {$product->name}: " . ($price !== null ? "₱{$price}" : 'no price found'));
            usleep(300000); // 0.3s delay between requests
        }

        $this->info('Done.');
        return self::SUCCESS;
    }
}