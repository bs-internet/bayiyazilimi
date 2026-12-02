<?php

declare(strict_types=1);

namespace App\Notifications\Shop;

use App\Mail\Shop\UnpaidPaymentLinksMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class UnpaidPaymentLinksNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{order_id: string, number: string, account: string, amount: string, days: int}>  $rows
     */
    public function __construct(
        public readonly array $rows,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): UnpaidPaymentLinksMail
    {
        return (new UnpaidPaymentLinksMail($this->rows))->to($notifiable->email);
    }
}
