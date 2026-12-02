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
 * Yönetici siparişin içeriğini (ürün, adet, fiyat, kargo) değiştirdi.
 */
class OrderUpdatedEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly User $causer,
        public readonly BigDecimal $previousTotal,
        public readonly bool $notify = false,
        public readonly ?string $note = null,
    ) {}
}
