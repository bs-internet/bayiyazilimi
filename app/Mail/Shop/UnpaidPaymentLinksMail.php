<?php

declare(strict_types=1);

namespace App\Mail\Shop;

use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Yöneticiye sabah özeti: kartla ödeme bağlantısı gönderilmiş ama ödenmemiş siparişler.
 */
class UnpaidPaymentLinksMail extends Mailable
{
    use Queueable;

    /**
     * @param  list<array{order_id: string, number: string, account: string, amount: string, days: int}>  $rows
     */
    public function __construct(
        public readonly array $rows,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __(':app — Ödenmemiş ödeme bağlantıları (:count sipariş)', ['app' => Branding::name(), 'count' => count($this->rows)]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.shop.unpaid-payment-links');
    }
}
