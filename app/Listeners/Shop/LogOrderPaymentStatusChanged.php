<?php

declare(strict_types=1);

namespace App\Listeners\Shop;

use App\Events\Shop\OrderPaymentStatusChangedEvent;

class LogOrderPaymentStatusChanged
{
    public function handle(OrderPaymentStatusChangedEvent $event): void
    {
        $activity = activity('order')
            ->performedOn($event->order)
            ->event('payment_status')
            ->withProperties(array_filter([
                'previous' => $event->previous->value,
                'status' => $event->order->payment_status->value,
                'reason' => $event->reason,
            ]));

        if ($event->causer !== null) {
            $activity->causedBy($event->causer);
        }

        $activity->log(__(':number numaralı siparişin ödeme durumu \':from\' → \':to\' oldu.', [
            'number' => $event->order->number,
            'from' => $event->previous->label(),
            'to' => $event->order->payment_status->label(),
        ]));
    }
}
