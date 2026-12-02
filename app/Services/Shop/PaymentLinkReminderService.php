<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Enums\Shop\PaymentStatus;
use App\Events\Shop\UnpaidPaymentLinksEvent;
use App\Models\Order;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Ödenmemiş kartla ödeme bağlantıları: bağlantısı `payment_link_reminder_days`
 * günden önce gönderilmiş ve hâlâ açık tutarı olan bayi siparişleri her sabah
 * yöneticilere tek özetle hatırlatılır (shop:send-due-reminders). Bağlantıdan
 * sonra GIVE_UP_AFTER_DAYS gün geçen sipariş listeden düşer.
 */
class PaymentLinkReminderService
{
    /** Bağlantı gönderildikten bu kadar gün sonra artık hatırlatılmaz. */
    public const GIVE_UP_AFTER_DAYS = 30;

    public function __construct(
        private readonly OrderPaymentLinkService $links,
    ) {}

    /** @return int özetteki sipariş sayısı (0: özet gitmedi) */
    public function run(?CarbonImmutable $now = null): int
    {
        $days = ShopSettings::int('payment_link_reminder_days');

        if ($days <= 0) {
            return 0;
        }

        $now ??= CarbonImmutable::now();
        $rows = [];

        Order::query()->withoutGlobalScopes()
            ->with('account')
            ->whereNotNull('payment_link_sent_at')
            ->where('payment_link_sent_at', '<=', $now->subDays($days))
            ->where('payment_link_sent_at', '>', $now->subDays(self::GIVE_UP_AFTER_DAYS))
            ->whereIn('payment_status', [PaymentStatus::Pending, PaymentStatus::Partial])
            ->orderBy('payment_link_sent_at')
            ->each(function (Order $order) use ($now, &$rows): void {
                $amount = $this->links->payableAmount($order);

                if ($amount === null) {
                    return;
                }

                $rows[] = [
                    'order_id' => (string) $order->id,
                    'number' => (string) $order->number,
                    'account' => (string) ($order->account->title ?? $order->customer_name),
                    'amount' => Money::format($amount),
                    'days' => (int) $order->payment_link_sent_at?->diffInDays($now),
                ];
            });

        if ($rows !== []) {
            UnpaidPaymentLinksEvent::dispatch($rows);
        }

        return count($rows);
    }
}
