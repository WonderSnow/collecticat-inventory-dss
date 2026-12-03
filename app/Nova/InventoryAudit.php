<?php

namespace App\Nova;

use Illuminate\Http\Request;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\DateTime;

class InventoryAudit extends Resource
{
    public static $group = "Records";

    public static function label()
    {
        return 'Audit Trail';
    }

    public static function singularLabel()
    {
        return 'Audit Record';
    }

    public static function availableForNavigation(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin() || $user->role === \App\Models\User::ROLE_ADMIN;
    }

    public function authorizedToUpdate(Request $request)
    {
        if ($request->has('action')) return true;
        return false;
    }

    public static function authorizedToCreate(\Illuminate\Http\Request $request)
    {
        return false;
    }

    public function authorizedToDelete(Request $request)
    {
        if ($request->has('action')) return true;
        return false;
    }

    /**
     * The model the resource corresponds to.
     *
     * @var string
     */
    public static $model = \App\Models\InventoryAudit::class;

    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public static $title = 'id';

    /**
     * The columns that should be searched.
     *
     * @var array
     */
    public static $search = [
        'id',
        'card_name',
        'changes',
        'action',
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
            ID::make()->sortable(),

            Text::make('Card Name', 'card_name'),

            Text::make('Action', function () {
                $action = $this->action;

                // Explicitly check if the action represents a sale/order confirmation
                if (in_array(strtolower($action), ['sold', 'order confirmed', 'confirmed'])) {
                    return 'Sold';
                }

                return ucfirst($action);
            }),

            Text::make('Changes', function () {
                $actionLower = strtolower($this->action);

                if ($actionLower === 'created' && empty($this->changes)) {
                    return '<span style="opacity:0.8;">All changes are applied.</span>';
                }

                $changes = $this->changes;

                if (is_string($changes)) {
                    $decoded = json_decode($changes, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $changes = $decoded;
                    } else {
                        return "<span>" . htmlspecialchars($changes) . "</span>";
                    }
                }

                if (!$changes) {
                    return '<span style="opacity:0.6;">No changes</span>';
                }

                // Handle flat array list of messages
                $isList = is_array($changes) && array_keys($changes) === range(0, count($changes) - 1);
                if ($isList) {
                    $output = [];
                    foreach ($changes as $line) {
                        $output[] = "<div style='margin-bottom:4px;'><span>" . htmlspecialchars($line) . "</span></div>";
                    }
                    return implode('', $output);
                }

                if (!is_array($changes)) {
                    return '<span style="opacity:0.6;">No changes</span>';
                }

                $output = [];

                foreach ($changes as $field => $values) {
                    if (is_array($values) && isset($values['old']) && isset($values['new'])) {
                        $old = $values['old'];
                        $new = $values['new'];

                        // Convert URLs into clickable labels
                        if (filter_var($old, FILTER_VALIDATE_URL)) {
                            $old = "<a href='{$old}' target='_blank' style='color:#60a5fa;'>Old</a>";
                        }

                        if (filter_var($new, FILTER_VALIDATE_URL)) {
                            $new = "<a href='{$new}' target='_blank' style='color:#34d399;'>New</a>";
                        }

                        $output[] = "
                            <div style='margin-bottom:4px;'>
                                <strong>" . ucfirst($field) . ":</strong>
                                <span>{$old}</span>
                                <span style='opacity:0.6;'>→</span>
                                <span>{$new}</span>
                            </div>
                        ";
                    } else {
                        $output[] = "
                            <div style='margin-bottom:4px;'>
                                <strong>" . ucfirst($field) . ":</strong>
                                <span>" . htmlspecialchars(is_array($values) ? json_encode($values) : $values) . "</span>
                            </div>
                        ";
                    }
                }

                return implode('', $output);
            })
            ->onlyOnIndex()
            ->sortable(false)
            ->asHtml(),

            Text::make('User', function () {
                return $this->user?->name ?? 'System';
            }),

            DateTime::make('Created At', function () {
                // If this audit record is tied to a product, display the product's original created_at timestamp
                if ($this->product_id && $product = \App\Models\Product::find($this->product_id)) {
                    return $product->created_at;
                }

                // Fallback to the audit record's own timestamp
                return $this->created_at;
            })->sortable(),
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
     * Get the filters available for the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function filters(Request $request)
    {
        return [];
    }

    /**
     * Get the lenses available for the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function lenses(Request $request)
    {
        return [];
    }

    /**
     * Get the actions available for the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function actions(Request $request)
    {
        return [];
    }

    public static function authorizedToViewAny(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin() || $user->role === \App\Models\User::ROLE_ADMIN;
    }
}