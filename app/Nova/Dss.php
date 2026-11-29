<?php

namespace App\Nova;

use App\Nova\Actions\RunInventoryForecast;
use Illuminate\Http\Request;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Currency;
use Laravel\Nova\Fields\Sparkline;
use Laravel\Nova\Http\Requests\NovaRequest;
use App\Nova\Actions\RestockProduct;

class Dss extends Resource
{
    public static $group = "";

    public static function availableForNavigation(Request $request)
    {
        if ($request->user()?->isSuperAdmin()) {
        return false;
    }
        return auth()->user()->role === \App\Models\User::ROLE_ADMIN;
    }

    public static function label()
    {
        return "Inventory";
    }

    public static function authorizedToCreate(Request $request)
    {
        return false;
    }

    public function authorizedToUpdate(Request $request)
    {
        return auth()->user()->role === \App\Models\User::ROLE_ADMIN;
    }

    public function authorizedToDelete(Request $request)
    {
        if ($request->has('action')) return true;
        return false;
    }

    public static $model = \App\Models\Product::class;

    public function title()
    {
        return "$this->name (Category: $this->category, Price: $this->price)";
    }

    public static $search = [
        'name',
        'category',
        'search_keyword',
        'card_set_category'
    ];

    public static function indexQuery(NovaRequest $request, $query)
    {
        $query->with(['predictions' => function ($q) {
            $q->latest('id');
        }]);

        // Priority tier:
        // 0 = Urgent: (default_stock between 1 and 5 AND current_stock < default_stock) OR (< 20%)
        // 1 = Notice: (< 40%)
        // 2 = Healthy: (>= 40% or default_stock <= 0)
        $prioritySql = "
            CASE
                WHEN COALESCE(default_stock, 0) > 0 AND (
                    (COALESCE(default_stock, 0) BETWEEN 1 AND 5 AND COALESCE(current_stock, 0) < COALESCE(default_stock, 0))
                    OR ((COALESCE(current_stock, 0) * 100.0) / default_stock) < 20
                ) THEN 0
                WHEN COALESCE(default_stock, 0) > 0 AND ((COALESCE(current_stock, 0) * 100.0) / default_stock) < 40 THEN 1
                ELSE 2
            END
        ";

        $ratioSql = "
            CASE
                WHEN COALESCE(default_stock, 0) > 0 THEN (COALESCE(current_stock, 0) * 100.0) / default_stock
                ELSE 999999
            END
        ";

        if (empty($request->get('orderBy'))) {
            $query->reorder()
                ->orderByRaw("{$prioritySql} ASC")
                ->orderByRaw("{$ratioSql} ASC")
                ->orderByRaw("(SELECT COUNT(*) FROM predictions WHERE predictions.product_id = products.id AND sales_quantity IS NOT NULL) DESC");
        } else {
            $direction = strtolower($request->get('orderByDirection', 'asc')) === 'desc' ? 'DESC' : 'ASC';
            $column = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $request->get('orderBy'));

            if ($column !== '') {
                $query->reorder()
                    ->orderByRaw("{$prioritySql} ASC")
                    ->orderBy($column, $direction);
            }
        }

        return $query;
    }

    public function fields(Request $request)
    {
        return [
            Sparkline::make('Sales Trend')
                ->hideFromIndex()
                ->hideFromDetail()
                ->data(function () {
                    return $this->orderItems()
                        ->whereHas('order', function ($query) {
                            $query->where('status', \App\Models\Order::STATUS_CONFIRMED);
                        })
                        ->selectRaw('DATE(created_at) as date, COUNT(*) as count')
                        ->groupBy('date')
                        ->orderBy('date', 'DESC')
                        ->pluck('count')
                        ->toArray();
                }),

            Text::make('Category', 'card_set_category')->rules(['required'])->sortable(),

            Text::make('Name', function () {
                $hasSales = $this->orderItems()
                    ->whereHas('order', function ($query) {
                        $query->where('status', \App\Models\Order::STATUS_CONFIRMED);
                    })
                    ->exists();

                if ($hasSales) {
                    return "<a href='/demand-frequency/{$this->id}' class='text-primary font-bold'>$this->name</a>";
                }

                return $this->name;
            })
                ->asHtml()
                ->sortable()
                ->rules('required', 'max:255'),

            Currency::make('Price')
                ->sortable()
                ->rules('required', 'min:0'),

            Text::make('Marketplace Recommended Price', function () {
                $comparison = $this->getTcgPhPriceComparison();

                if (! $comparison['has_price']) {
                    return "<span style='color: #9ca3af; font-size: 12px;'>Same Price</span>";
                }

                $recommended = '₱' . number_format($comparison['recommended'], 2);
                $diff = $comparison['diff'];

                if ($diff < 0) {
                    $deduct = '₱' . number_format(abs($diff), 2);
                    return "
                        <div style='line-height: 1.35;'>
                            <div style='font-weight: 600;'>{$recommended}</div>
                            <div style='color: #ef4444; font-size: 12px; font-weight: 600;'>
                                &#8595; Deduct {$deduct}
                            </div>
                        </div>
                    ";
                }

                if ($diff > 0) {
                    $add = '₱' . number_format($diff, 2);
                    return "
                        <div style='line-height: 1.35;'>
                            <div style='font-weight: 600;'>{$recommended}</div>
                            <div style='color: #22c55e; font-size: 12px; font-weight: 600;'>
                                &#8593; Add {$add}
                            </div>
                        </div>
                    ";
                }

                return "
                    <div style='line-height: 1.35;'>
                        <div style='font-weight: 600;'>{$recommended}</div>
                        <div style='color: #9ca3af; font-size: 12px;'>Same Price</div>
                    </div>
                ";
            })->asHtml(),

            Text::make('Demand Trend', function () {
                $trend = $this->getTcgPlayerDemandTrend();

                if (! $trend['has_data']) {
                    return "<span style='color: #9ca3af; font-size: 12px;'>No Trend Data</span>";
                }

                $absPct = number_format(abs($trend['percent']), 2) . '%';

                if ($trend['percent'] > 0) {
                    return "
                        <div style='line-height: 1.35;'>
                            <div style='color: #22c55e; font-size: 13px; font-weight: 700;'>
                                High (+{$absPct})
                            </div>
                        </div>
                    ";
                }

                if ($trend['percent'] < 0) {
                    return "
                        <div style='line-height: 1.35;'>
                            <div style='color: #ef4444; font-size: 13px; font-weight: 700;'>
                                Low (-{$absPct})
                            </div>
                        </div>
                    ";
                }

                return "
                    <div style='line-height: 1.35;'>
                        <div style='color: #9ca3af; font-size: 12px; font-weight: 600;'>
                            Steady (0.00%)
                        </div>
                    </div>
                ";
            })->asHtml(),

            Number::make('Default Stock', 'default_stock')
                ->sortable()
                ->rules('required', 'min:0'),

            Number::make('Current Stock', 'current_stock')
                ->sortable()
                ->rules('required', 'min:0'),

            Text::make('Stock Alert', function () {
                $default = (float) ($this->default_stock ?? 0);
                $current = (float) ($this->current_stock ?? 0);

                if ($default <= 0) {
                    return "<span style='color: #9ca3af; font-size: 12px;'>N/A</span>";
                }

                $pct = round(($current / $default) * 100, 1);
                $isLowDefaultCritical = ($default >= 1 && $default <= 5 && $current < $default);

                if ($isLowDefaultCritical || $pct < 20) {
                    return "
                        <div style='line-height: 1.35; max-width: 210px; white-space: normal;'>
                            <div style='color: #ef4444; font-size: 12px; font-weight: 800;'>
                                &#9888; URGENT ({$pct}%): Stock is critically low! Restock/increase immediately.
                            </div>
                        </div>
                    ";
                }

                if ($pct < 40) {
                    return "
                        <div style='line-height: 1.35; max-width: 210px; white-space: normal;'>
                            <div style='color: #f59e0b; font-size: 12px; font-weight: 700;'>
                                &#9888; Notice ({$pct}%): Stock should already be restocked/increased.
                            </div>
                        </div>
                    ";
                }

                return "<span style='color: #22c55e; font-size: 12px; font-weight: 600;'>Healthy ({$pct}%)</span>";
            })->asHtml(),

            Text::make('Predictions (P/R)', function () {
                $intervals = [
                    'day' => 'Next Day',
                    'week' => 'Next Week',
                    'month' => 'Next Month',
                    'year' => 'Next Year',
                ];

                $data = [];
                $predictionsByInterval = $this->predictions->groupBy('interval');

                foreach ($intervals as $key => $label) {
                    $prediction = $predictionsByInterval->get($key)?->first();

                    if (! $prediction) {
                        $data[$key] = "<span style='color: #7755ff;' class='text-xs font-medium'>Insufficient Data.</span>";
                    } else {
                        $sales = $prediction->sales_quantity;
                        $rec = $prediction->stock_recommendation;
                        $s = $rec > 0 ? '+' : '';
                        $data[$key] = "<span>{$sales} / {$s}{$rec}</span>";
                    }
                }

                $jsonData = htmlspecialchars(json_encode($data), ENT_QUOTES, 'UTF-8');
                $id = "pred-{$this->id}";

                return "
                    <div style='min-width:150px'>
                        <select 
                            onchange='
                                var data = JSON.parse(this.dataset.pred);
                                document.getElementById(\"{$id}\").innerHTML = data[this.value];
                            '
                            data-pred='{$jsonData}'
                            style='width:100% !important; font-size:12px !important; margin-bottom:4px !important; padding:4px !important; background-color: #000000 !important; color: #ffffff !important; border: 1px solid #374151 !important; border-radius:4px !important;'>
                            <option value='day' style='background-color: #000000; color: #ffffff;'>Next Day</option>
                            <option value='week' style='background-color: #000000; color: #ffffff;'>Next Week</option>
                            <option value='month' style='background-color: #000000; color: #ffffff;'>Next Month</option>
                            <option value='year' style='background-color: #000000; color: #ffffff;'>Next Year</option>
                        </select>

                        <div id='{$id}' class='dss-prediction-text' style='text-align: center !important; font-size: 16px !important;'>
                            {$data['day']}
                        </div>
                    </div>
                ";
            })->asHtml(),
        ];
    }

    public function cards(Request $request)
    {
        return [];
    }

    public function filters(Request $request)
    {
        return [
            new \App\Nova\Filters\PriceRangeFilter,
        ];
    }

    public function lenses(Request $request)
    {
        return [];
    }

    public function actions(Request $request)
    {
        return [
            RunInventoryForecast::make()->standalone(),
            new RestockProduct,
        ];
    }
}