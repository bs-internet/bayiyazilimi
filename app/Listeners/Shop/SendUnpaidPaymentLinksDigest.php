<?php

declare(strict_types=1);

namespace App\Listeners\Shop;

use App\Events\Shop\UnpaidPaymentLinksEvent;
use App\Models\User;
use App\Notifications\Shop\UnpaidPaymentLinksNotification;
use Illuminate\Support\Facades\Notification;

/**
 * Ödenmemiş ödeme bağlantıları özeti, ödeme bağlantısı gönderebilen
 * (`panel.shop.orders.payment-link`; Super Admin dahil) aktif yöneticilere gider.
 */
class SendUnpaidPaymentLinksDigest
{
    public function handle(UnpaidPaymentLinksEvent $event): void
    {
        $admins = User::query()
            ->admin()
            ->active()
            ->get()
            ->filter(fn (User $user) => $user->can('panel.shop.orders.payment-link'));

        if ($admins->isNotEmpty()) {
            Notification::send($admins, new UnpaidPaymentLinksNotification($event->rows));
        }
    }
}
