<?php

declare(strict_types=1);

namespace App\Events\Shop;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ödeme bağlantısı gönderilmiş ama ödenmemiş siparişlerin sabah özeti hazır
 * (PaymentLinkReminderService).
 */
class UnpaidPaymentLinksEvent
{
    use Dispatchable;

    /**
     * @param  list<array{order_id: string, number: string, account: string, amount: string, days: int}>  $rows
     */
    public function __construct(
        public readonly array $rows,
    ) {}
}
