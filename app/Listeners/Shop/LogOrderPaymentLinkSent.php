<?php

declare(strict_types=1);

namespace App\Listeners\Shop;

use App\Concerns\LogsActivity;
use App\Events\Shop\OrderPaymentLinkSentEvent;
use App\Support\Money;

class LogOrderPaymentLinkSent
{
    use LogsActivity;

    public function handle(OrderPaymentLinkSentEvent $event): void
    {
        $this->logActivity(
            logName: 'order',
            subject: $event->order,
            causer: $event->causer,
            event: 'payment_link',
            message: __(':name, :number numaralı sipariş için :amount tutarında ödeme bağlantısı gönderdi.', [
                'name' => $event->causer->name,
                'number' => $event->order->number,
                'amount' => Money::format($event->amount),
            ]),
        );
    }
}
