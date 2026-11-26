<?php

namespace App\Models;

use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use App\Models\InventoryAudit;
use App\Services\GoogleSheetService;

class Product extends Model
{
    use HasFactory;

    // Temporary attribute to track custom audit action (e.g. 'sold') during runtime updates
    public $auditAction = null;

    public function getPidAttribute()
    {
        $service = app(GoogleSheetService::class);

        $rows = $service->getRows('Sheet1!A2:C1000');

        if (!$rows) {
            return null;
        }

        foreach ($rows as $row) {
            $pid = $row[0] ?? null;
            $name = $row[2] ?? null;

            if ($name === $this->name) {
                return $pid;
            }
        }

        return null;
    }

    const CATEGORY_SINGLE = "Single";
    const CATEGORY_BUNDLE = "Bundle";

    protected $fillable = [
        "name",
        "price",
        "category",
        "sheet_id",
        "card_set_category",
        "search_keyword",
        "image",
        "default_stock",
        "current_stock",
        "remarks",
        "is_archived",
        "stockout",
        "rarity",
        "card_set_treatment"
    ];

    protected static function boot()
    {
        parent::boot();

        // Check for unique PID (sheet_id) before creating or updating
        static::saving(function ($product) {
            if ($product->sheet_id) {
                $exists = static::where('sheet_id', $product->sheet_id)
                    ->where('id', '!=', $product->id) // Exclude current record on updates
                    ->exists();

                if ($exists) {
                    throw new \Exception("The PID ({$product->sheet_id}) is already assigned to another product.");
                }
            }
        });

        // When product is created
        static::created(function ($product) {
            InventoryAudit::create([
                'product_id' => $product->id,
                'user_id' => Auth::id(),
                'card_name' => $product->name,
                'action' => 'Created',
                'changes' => 'All fields are new'
            ]);
        });

        // When product is updated
        static::updating(function ($product) {
            $dirty = $product->getDirty();

            if (empty($dirty)) {
                return;
            }

            $changes = [];

            foreach ($dirty as $field => $newValue) {
                $changes[$field] = [
                    'old' => $product->getOriginal($field),
                    'new' => $newValue
                ];
            }

            $action = $product->auditAction ?? 'edited';

            InventoryAudit::create([
                'product_id' => $product->id,
                'user_id' => auth()->id(),
                'card_name' => $product->name,
                'action' => $action,
                'changes' => json_encode($changes)
            ]);
        });
    }

    public function audits()
    {
        return $this->hasMany(InventoryAudit::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class, "product_id");
    }

    public function predictions()
    {
        return $this->hasMany(Prediction::class, "product_id");
    }

    public function getBundleContents()
    {
        return Cache::remember('bundle_data', 3600, function () {
            $url = "https://docs.google.com/spreadsheets/d/e/2PACX-1vTTgTgpDAtnUajTrzTuH0Vqi62pfuJ0qLPlkE4yFjCY9c76eL6CCt2310nxwBMKp61BKfa85ZapwAbv/pub?output=csv";
            $csv = file_get_contents($url);
            $rows = array_map('str_getcsv', explode("\n", $csv));
            
            $data = [];
            foreach ($rows as $row) {
                // Assuming Column 0 is PID and Column 2 (Index 2) is Contents
                if (isset($row[0])) {
                    $data[$row[0]] = $row[2] ?? 'No contents listed';
                }
            }
            return $data;
        });
    }

    public function hasPendingOrder()
    {
        return \App\Models\OrderItem::where('product_id', $this->id)
            ->whereHas('order', function ($q) {
                $q->where('status', \App\Models\Order::STATUS_PENDING);
            })
            ->exists();
    }

    /**
     * Fetch recommended market price from tcgph.com (cached for 12 hours).
     */
    public function getTcgPhPriceComparison(): array
    {
        $recommended = app(\App\Services\TcgPhPriceService::class)->getCachedPrice($this);

        if ($recommended === null) {
            return [
                'has_price' => false,
                'recommended' => null,
                'diff' => 0,
            ];
        }

        $current = (float) $this->price;
        $diff = round($recommended - $current, 2);

        return [
            'has_price' => true,
            'recommended' => $recommended,
            'diff' => $diff,
        ];
    }

    public function getTcgPlayerDemandTrend(): array
    {
        return app(\App\Services\TcgPlayerTrendService::class)->getCachedTrend($this);
    }
}