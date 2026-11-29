<?php

namespace App\Nova;

use Laravel\Nova\Fields\ID;
use Illuminate\Http\Request;
use Laravel\Nova\Fields\Date;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Http\Requests\NovaRequest;
use Laravel\Nova\Fields\DateTime;

class ArchivedUser extends Resource
{
    public static $group = "Records";

    public static $model = \App\Models\User::class;

    public static $title = 'name';

    public static $search = [
        'id', 'name', 'email',
    ];

    public static function label()
    {
        return 'Archived Users';
    }

    public static function singularLabel()
    {
        return 'Archived User';
    }

    public static function availableForNavigation(Request $request)
    {
        return $request->user()?->isSuperAdmin() ?? false;
    }

    public static function authorizedToViewAny(Request $request)
    {
        return $request->user()?->isSuperAdmin() ?? false;
    }

    // authorizedToCreate is static in Nova
    public static function authorizedToCreate(Request $request)
    {
        return false;
    }

    // authorizedToUpdate must be non-static
    public function authorizedToUpdate(Request $request)
    {
        return false;
    }

    // authorizedToDelete must be non-static
    public function authorizedToDelete(Request $request)
    {
        return false;
    }

    public static function indexQuery(NovaRequest $request, $query)
    {
        return $query->where('status', 'ARCHIVE');
    }

    public function fields(Request $request)
    {
        return [
            Select::make('Role')
                ->options([
                    \App\Models\User::ROLE_ADMIN => 'Administrator',
                    \App\Models\User::ROLE_EMPLOYEE => 'Employee',
                ])
                ->displayUsing(function ($value) {
                    if ($this->isSuperAdmin()) {
                        return \App\Models\User::ROLE_SUPER_ADMIN;
                    }

                    return $this->role_display;
                })
                ->sortable(),

            Text::make('Name')
                ->sortable(),

            Text::make('Email')
                ->sortable(),

            Text::make('Status', function () {
                return 'ARCHIVE';
            }),

            Date::make('Verified At')
                ->sortable()
                ->nullable(),

            Text::make('Date Archived', function () {
                return $this->updated_at?->toDateString() ?? 'N/A';
            }),

            DateTime::make('Created At', 'created_at')
                ->exceptOnForms()
                ->hideFromIndex(),

            Text::make('Created By', function () {
                if (strtolower((string) $this->email) === 'admin@yopmail.com') {
                    return '—';
                }

                $audit = \App\Models\InventoryAudit::where('card_name', 'User: ' . $this->name)
                    ->where('action', 'Created')
                    ->with('user')
                    ->first();

                return $audit && $audit->user ? $audit->user->name : 'Inventory Administrator';
            })->hideFromIndex(),
        ];
    }

    public function cards(Request $request)
    {
        return [];
    }

    public function filters(Request $request)
    {
        return [];
    }

    public function lenses(Request $request)
    {
        return [];
    }

    public function actions(Request $request)
    {
        return [];
    }
}