<?php

declare(strict_types=1);

namespace App\Listeners\Shop;

use App\Events\Shop\OrderPaymentLinkSentEvent;
use App\Notifications\Shop\OrderPaymentLinkNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Siparişin kartla ödeme bağlantısı bayiye (siparişin e-posta adresine) gider.
 */
class SendOrderPaymentLink
{
    public function handle(OrderPaymentLinkSentEvent $event): void
    {
        if (! filled($event->order->email)) {
            return;
        }

        Notification::route('mail', $event->order->email)
            ->notify(new OrderPaymentLinkNotification($event->order, (string) $event->amount));
    }
}
