<?php

namespace App\Nova;

use App\Nova\Actions\AddToCart;
use App\Nova\Actions\RemoveToCart;
use App\Nova\Actions\RunInventoryForecast;
use App\Nova\Actions\SyncDatabase;
use Laravel\Nova\Fields\ID;
use Illuminate\Http\Request;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Currency;
use Laravel\Nova\Fields\Image;
use Laravel\Nova\Fields\Sparkline;
use Laravel\Nova\Http\Requests\NovaRequest;
use App\Services\GoogleSheetService;

class Product extends Resource
{
    public static $group = "";

    public static function authorizedToCreate(Request $request)
    {
        if (auth()->user()->role === \App\Models\User::ROLE_ADMIN) {
            return true;
        }
        return false;
    }

    public function authorizedToUpdate(Request $request)
    {
        // Always allow Admins
        if ($request->user()?->role === \App\Models\User::ROLE_ADMIN) {
            return true;
        }

        // Allow Employees ONLY when executing Nova actions
        if ($request->is('nova-api/*/action*')) {
            return true;
        }

        return false;
    }

    public function authorizedToDelete(Request $request)
    {
        return false;
    }

    /**
     * The model the resource corresponds to.
     *
     * @var string
     */
    public static $model = \App\Models\Product::class;

    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public function title()
    {
        return "$this->name (Category: $this->category, Price: $this->price)";
    }

    /**
     * The columns that should be searched.
     *
     * @var array
     */
    public static $search = [
        "name",
        "sheet_id",
        "category",
        "card_set_category",
        "remarks",
        "rarity",
        "image",
        "card_set_treatment",
        "search_keyword"
    ];

    /**
     * Get the fields displayed by the resource.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function fields(Request $request)
    {
        return [
            Text::make("Product Identification Digit", "sheet_id")
                ->rules([
                    'required',
                    function ($attribute, $value, $fail) {
                        if (!preg_match('/^P\d+$/', $value)) {
                            $fail('This is an invalid Product ID. Format: P followed by digits (e.g., P12345).');
                        }
                    },
                ])
                ->creationRules("unique:products,sheet_id")
                ->updateRules("unique:products,sheet_id,{{resourceId}}")
                ->sortable(),

            // Replaced Type Select field with Card Treatment (only on forms)
            Text::make("Card Treatment", "card_set_treatment")
                ->rules([
                    'nullable',
                    function ($attribute, $value, $fail) {
                        if (!empty($value) && !preg_match('/^[a-zA-Z\s\-\(\),]+$/', $value)) {
                            $fail('The entered card treatment is invalid.');
                        }
                    },
                ])
                ->onlyOnForms(),

            Text::make("Category", "card_set_category")
                ->rules(["required"])
                ->sortable(),

            Text::make("Photo", function () {
                $img = $this->image;
                return $img ? '<img src="' . $img . '" width="80">' : "";
            })->asHtml(),

            Text::make("Image", "image")
                ->rules([
                    'required',
                    function ($attribute, $value, $fail) {
                        $isValidUrl = filter_var($value, FILTER_VALIDATE_URL) !== false;
                        $isExactPlaceholder = $value === 'Image not yet available';

                        if (!$isValidUrl && !$isExactPlaceholder) {
                            $fail('The image must be a valid URL or "Image not yet available".');
                        }
                    },
                ])
                ->onlyOnForms(),

            Text::make("Name", function () {
                $name = $this->name ?? "Unnamed Product";

                // =========================
                // SINGLE CARDS
                // =========================
                if ($this->category === \App\Models\Product::CATEGORY_SINGLE) {
                    $rarity = $this->rarity;
                    $treatment = $this->card_set_treatment;

                    if ($rarity || $treatment) {
                        $tooltip = '';

                        if ($rarity) {
                            $tooltip .= 'Rarity: ' . $rarity;
                        }

                        if ($treatment) {
                            $tooltip .= ($tooltip ? "\n" : '') . 'Card Treatment: ' . $treatment;
                        }

                        return '<span title="' . e($tooltip) . '" style="cursor: help; white-space: pre-line;">'
                            . e($name) .
                        '</span>';
                    }

                    return e($name);
                }

                // =========================
                // BUNDLES
                // =========================
                static $rarities = null;

                if ($rarities === null) {
                    $service = app(\App\Services\GoogleSheetService::class);
                    $rarities = $service->getAllBundleRarities();
                }

                $sheetCategory = strtolower($this->card_set_category ?? '');
                $bundleRarity = null;

                foreach ($rarities as $sheetName => $sheetRarity) {
                    if (str_contains($sheetCategory, strtolower($sheetName))) {
                        $bundleRarity = $sheetRarity;
                        break;
                    }
                }

                // Fallback to database 'rarity' attribute if not matched from Google Sheet
                $displayRarity = $bundleRarity ?: $this->rarity;
                $treatment = $this->card_set_treatment;

                if ($displayRarity || $treatment) {
                    $tooltip = '';

                    if ($displayRarity) {
                        $tooltip .= 'Rarity: ' . $displayRarity;
                    }

                    if ($treatment) {
                        $tooltip .= ($tooltip ? "\n" : '') . 'Card Treatment: ' . $treatment;
                    }

                    return '<span title="' . e($tooltip) . '" style="cursor: help; white-space: pre-line;">'
                        . e($name) .
                    '</span>';
                }

                return e($name);
            })
            ->asHtml()
            ->sortable()
            ->exceptOnForms(),

            Text::make("Search Keywords", "search_keyword")
                ->hideFromIndex()
                ->rules(["required"])
                ->sortable(),

            Currency::make("Price")
                ->sortable()
                ->rules("required", "numeric", "min:1"),

            Number::make('Default Stock', 'default_stock')
                ->rules('required','integer','min:0')
                ->sortable()
                ->hideFromIndex(),

            // Replaced Stockout with Rarity (only on forms)
            // Replaced Text with Select dropdown for Rarity
            Select::make("Rarity", "rarity")
                ->options([
                    'Mythic' => 'Mythic',
                    'Rare' => 'Rare',
                    'Uncommon' => 'Uncommon',
                    'Common' => 'Common',
                    'Artifact' => 'Artifact',
                    'Land' => 'Land',
                    'Token' => 'Token',
                ])
                ->onlyOnForms()
                ->rules('required', 'in:Mythic,Rare,Uncommon,Common,Artifact,Land,Token'),

            Number::make("Current Stock", "current_stock")
                ->rules('required','integer','min:0')
                ->sortable(),

            Text::make('Product Name', 'name')
                ->sortable()
                ->rules('required', 'max:255')
                ->onlyOnForms(),
        ];
    }

    /**
     * Get the cards available for the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function cards(Request $request)
    {
        return [];
    }

    /**
     * Get the filters available for the resource.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function filters(Request $request)
    {
        return [
            \App\Nova\Filters\FilterByCategory::make(),
            new \App\Nova\Filters\PriceRangeFilter,
        ];
    }

    /**
     * Get the lenses available for the resource.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function lenses(Request $request)
    {
        return [];
    }

    /**
     * Get the actions available for the resource.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function actions(Request $request)
    {
        // Handle action execution requests
        if ($request->has("action")) {
            return [
                AddToCart::make()->onlyOnTableRow(),
                RemoveToCart::make()->onlyOnTableRow(),
            ];
        }

        $actions = [];

        // Inline Row / Cart Actions logic
        if ($this->resource->exists) {
            $INSIDE_CART = $this->orderItems()
                ->whereHas("order", function ($query) {
                    $query->where("employee_id", auth()->id())
                          ->whereIn("status", [\App\Models\Order::STATUS_PENDING]);
                })
                ->exists();

            if ($INSIDE_CART) {
                $actions[] = RemoveToCart::make()->onlyOnTableRow();
            } elseif ($this->current_stock > 0) {
                $actions[] = AddToCart::make()->onlyOnTableRow();
            }
        }

        return $actions;   
    }

    public static function indexQuery(NovaRequest $request, $query)
    {
        // Filter out rows where category is 'Bundle'
        return $query->where('category', '!=', \App\Models\Product::CATEGORY_BUNDLE);
    }

    public static function availableForNavigation(Request $request)
    {
        if ($request->user()?->isSuperAdmin()) {
            return false;
        }

        return true;
    }
}