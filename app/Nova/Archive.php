<?php

namespace App\Nova;

use Illuminate\Http\Request;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\DateTime;

class Archive extends Resource
{
    public static $group = "Records";

    // Use these methods to explicitly define the sidebar name and plural label
    public static function label()
    {
        return 'Archived Products';
    }

    public static function singularLabel()
    {
        return 'Archived Product';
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
    public static $title = 'id';

    public static function indexQuery(NovaRequest $request, $query)
    {
        return $query
            ->where('default_stock', 0)
            ->where('current_stock', 0);
    }

    /**
     * The columns that should be searched.
     *
     * @var array
     */
    public static $search = [
        'id',
        'sheet_id',
        'name',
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
            Text::make('PID', 'sheet_id')->sortable(),

            Text::make('Name'),

            // Image column placed beside the Name column
            Text::make('Image', function () {
                $img = $this->image;
                // If it's a valid link, render thumbnail; otherwise show text/placeholder
                if ($img && $img !== 'Image not yet found' && filter_var($img, FILTER_VALIDATE_URL)) {
                    return '<img src="' . $img . '" width="60" style="border-radius: 4px;">';
                }
                return e($img ?? 'Image not yet found');
            })->asHtml(),

            DateTime::make('Archived At', function () {
                return $this->updated_at;
            }),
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

    public function authorizedToDelete(Request $request)
    {
        return false;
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

    public static function availableForNavigation(Request $request)
    {
        if ($request->user()?->isSuperAdmin()) {
            return false;
        }

        return true;
    }
}