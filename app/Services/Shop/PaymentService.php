<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Enums\Shop\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Str;

/**
 * Ödeme kaydının (`payments.status`) tek yazım noktası. Geçiş haritası
 * `PaymentStatus::paymentTargets()`; haritada olmayan geçiş kod hatasıdır.
 * Kilit çağıranın sorumluluğundadır (ödeme ya da sipariş satırı kilitli
 * transaction içinde çağrılır).
 */
class PaymentService
{
    /**
     * @param  array<string, mixed>  $attributes  durumla birlikte yazılacak alanlar (paid_at, failed_reason …)
     */
    public function transition(Payment $payment, PaymentStatus $to, array $attributes = []): void
    {
        $payment->status->assertPaymentTransition($to);

        if (array_key_exists('failed_reason', $attributes) && is_string($attributes['failed_reason'])) {
            $attributes['failed_reason'] = Str::limit($attributes['failed_reason'], 250);
        }

        $payment->forceFill([...$attributes, 'status' => $to])->save();
    }

    /**
     * Siparişin bekleyen ödemeleri başarısız (sipariş kilitliyken).
     */
    public function failPending(Order $order, string $reason): void
    {
        $order->payments()->where('status', PaymentStatus::Pending)->get()
            ->each(fn (Payment $payment) => $this->transition($payment, PaymentStatus::Failed, ['failed_reason' => $reason]));
    }

    /**
     * Bekleyen tek ödemeyi koşullu kapatır (süre aşımı): ödeme kilitli yeniden okunur,
     * bu arada sonuçlandıysa dokunulmaz. Kapattıysa true.
     */
    public function failIfPending(Payment $payment, string $reason): bool
    {
        $locked = Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($payment->id);

        if ($locked === null || $locked->status !== PaymentStatus::Pending) {
            return false;
        }

        $this->transition($locked, PaymentStatus::Failed, ['failed_reason' => $reason]);

        return true;
    }
}
