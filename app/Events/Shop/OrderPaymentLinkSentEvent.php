<?php

declare(strict_types=1);

namespace App\Events\Shop;

use App\Models\Order;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Yönetici bayiye siparişin kartla ödeme bağlantısını gönderdi (tutar ana para biriminde).
 */
class OrderPaymentLinkSentEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly User $causer,
        public readonly BigDecimal $amount,
    ) {}
}
