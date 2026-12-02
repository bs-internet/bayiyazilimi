<?php

declare(strict_types=1);

namespace App\Listeners\Shop;

use App\Events\Shop\OrderUpdatedEvent;
use App\Notifications\Shop\OrderUpdatedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Yönetici "bayiye bildir" dediyse sipariş içeriğinin değiştiği e-postayla bildirilir.
 */
class SendOrderUpdatedNotification
{
    public function handle(OrderUpdatedEvent $event): void
    {
        if (! $event->notify || ! filled($event->order->email)) {
            return;
        }

        Notification::route('mail', $event->order->email)
            ->notify(new OrderUpdatedNotification($event->order, $event->note));
    }
}
