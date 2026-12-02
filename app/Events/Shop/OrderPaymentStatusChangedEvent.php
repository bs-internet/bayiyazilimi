<?php

declare(strict_types=1);

namespace App\Events\Shop;

use App\Enums\Shop\OrderStatus;
use App\Enums\Shop\PaymentStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Siparişin ödeme durumu "Ödendi" dışında bir duruma geçti: ödeme başarısız
 * (sağlayıcı, süre aşımı ya da yönetici), yönetici ödemeyi geri aldı ya da
 * iade edildi işaretledi. "Ödendi" için OrderPaidEvent yayılır. Causer null
 * ise sistem işlemidir.
 */
class OrderPaymentStatusChangedEvent
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly PaymentStatus $previous,
        public readonly OrderStatus $previousStatus,
        public readonly ?User $causer = null,
        public readonly ?string $reason = null,
    ) {}
}
