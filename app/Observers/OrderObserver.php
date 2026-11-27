<?php

namespace App\Observers;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Laravel\Nova\Notifications\NovaNotification;
use Laravel\Nova\URL;

class OrderObserver
{
    public function updated(Order $order): void
    {
        if (! $order->wasChanged('status') || $order->status !== Order::STATUS_CONFIRMED) {
            return;
        }

        $order->loadMissing('orderItems.product');

        $urgentItems = [];
        $warningItems = [];

        foreach ($order->orderItems as $item) {
            $product = $item->product;
            if (! $product) {
                continue;
            }

            $defaultStock = (float) ($product->default_stock ?? 0);
            $currentStock = (float) ($product->current_stock ?? 0);

            if ($defaultStock <= 0) {
                continue;
            }

            $percentage = round(($currentStock / $defaultStock) * 100, 2);

            // Low default stock (1-5): any loss of at least 1 stock is immediately critical
            $isLowDefaultCritical = ($defaultStock >= 1 && $defaultStock <= 5 && $currentStock < $defaultStock);

            if ($isLowDefaultCritical || $percentage < 20) {
                $urgentItems[] = "{$product->name} ({$currentStock}/{$defaultStock} - {$percentage}%)";
            } elseif ($percentage < 40) {
                $warningItems[] = "{$product->name} ({$currentStock}/{$defaultStock} - {$percentage}%)";
            }
        }

        if (empty($urgentItems) && empty($warningItems)) {
            return;
        }

        $messages = [];

        if (! empty($urgentItems)) {
            $messages[] = 'URGENT RESTOCK REQUIRED: ' . implode(', ', $urgentItems) . ' — Stock is critically low and must be restocked/increased immediately!';
        }

        if (! empty($warningItems)) {
            $messages[] = 'RESTOCK NOTICE (Below 40%): ' . implode(', ', $warningItems) . ' — Stock should already be restocked/increased.';
        }

        $fullMessage = implode(' | ', $messages);

        if (request()->hasSession()) {
            session()->flash('stock_alert', $fullMessage);
        }

        Log::warning('Inventory Restock Threshold Reached', [
            'order_id' => $order->id,
            'urgent' => $urgentItems,
            'warning' => $warningItems,
        ]);

        if (class_exists(NovaNotification::class)) {
            $admins = User::where('role', User::ROLE_ADMIN)->get();

            foreach ($admins as $admin) {
                if (! empty($urgentItems)) {
                    $admin->notify(
                        NovaNotification::make()
                            ->message('URGENT RESTOCK: ' . implode(', ', $urgentItems) . ' — Stock must be increased immediately!')
                            ->action('View Inventory', URL::make('/resources/dsses'))
                            ->icon('exclamation-circle')
                            ->type('error')
                    );
                }

                if (! empty($warningItems)) {
                    $admin->notify(
                        NovaNotification::make()
                            ->message('Restock Recommended (<40%): ' . implode(', ', $warningItems) . ' — Stock should already be restocked/increased.')
                            ->action('View Inventory', URL::make('/resources/dsses'))
                            ->icon('exclamation-circle')
                            ->type('warning')
                    );
                }
            }
        }
    }
}