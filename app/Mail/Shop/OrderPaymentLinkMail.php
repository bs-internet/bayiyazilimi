<?php

declare(strict_types=1);

namespace App\Mail\Shop;

use App\Models\Order;
use App\Support\Branding;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Siparişin kartla ödeme bağlantısı: bayi kendi panelinde siparişini açar ve
 * güvenli ödeme sayfasında (3D) kartını kendisi girer.
 */
class OrderPaymentLinkMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly string $amount,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __(':app — Sipariş :number için ödeme bağlantısı', ['app' => Branding::name(), 'number' => $this->order->number]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.shop.order-payment-link',
            with: [
                'formattedAmount' => Money::format($this->amount),
                'payUrl' => route('app.shop.orders.show', ['order' => $this->order->id, 'ode' => 1]),
            ],
        );
    }
}
