<?php

declare(strict_types=1);

namespace App\Listeners\Shop;

use App\Concerns\LogsActivity;
use App\Events\Shop\OrderUpdatedEvent;
use App\Support\Money;

class LogOrderUpdated
{
    use LogsActivity;

    public function handle(OrderUpdatedEvent $event): void
    {
        $this->logActivity(
            logName: 'order',
            subject: $event->order,
            causer: $event->causer,
            event: 'updated',
            message: __(':name, :number numaralı siparişin içeriğini düzenledi (toplam :old → :new).', [
                'name' => $event->causer->name,
                'number' => $event->order->number,
                'old' => Money::formatIn($event->previousTotal, $event->order->currency_code),
                'new' => Money::formatIn($event->order->grand_total, $event->order->currency_code),
            ]),
        );
    }
}
