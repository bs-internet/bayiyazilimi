<?php

declare(strict_types=1);

namespace App\Notifications\Shop;

use App\Mail\Shop\UnappliedPaymentAdminMail;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class UnappliedPaymentAdminNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?Order $order,
        public readonly Payment $payment,
        public readonly string $reason,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): UnappliedPaymentAdminMail
    {
        return (new UnappliedPaymentAdminMail($this->order, $this->payment, $this->reason))->to($notifiable->email);
    }

    /**
     * @return array<string, string>
     */
    public function toArray(object $notifiable): array
    {
        $replace = [
            'amount' => Money::number($this->payment->amount),
            'currency' => $this->payment->currency_code,
            'reason' => $this->reason,
        ];

        return [
            'type' => 'shop.unapplied_payment',
            'order_id' => $this->order?->id,
            'title' => $this->order !== null
                ? __(':number siparişine uygulanamayan ödeme', ['number' => $this->order->number])
                : __('Siparişi oluşturulamayan kart ödemesi: :reference', ['reference' => $this->payment->merchant_oid]),
            'message' => $this->order !== null
                ? __(':amount :currency ödeme alındı (:reason); siparişi yeniden açın ya da ödemeyi iade edin.', $replace)
                : __(':amount :currency ödeme alındı (:reason); müşteriyle görüşüp siparişi elle açın ya da ödemeyi iade edin.', $replace),
        ];
    }
}
