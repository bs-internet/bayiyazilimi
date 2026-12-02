<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Enums\Shop\OrderStatus;
use App\Enums\Shop\PaymentStatus;
use App\Enums\Shop\TransactionType;
use App\Events\Shop\OrderPaymentLinkSentEvent;
use App\Exceptions\Shop\ShopException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Support\Money;
use App\Support\Payments\HostedCardGateway;
use App\Support\Payments\PaymentContext;
use App\Support\Payments\PaymentRegistry;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Bayi siparişinin kartla ödenmesi: yönetici bayiye ödeme bağlantısı gönderir,
 * bayi kendi panelinde siparişinden kart sürücüsünün güvenli (3D) sayfasına geçer.
 * Kart bilgisi panel kullanıcısının eline hiç geçmez.
 *
 * Ödenecek tutar siparişin açık borcudur (ana para biriminde): cari borcu yazılmış
 * siparişte kapanmamış kısmı, ödeme bekleyen siparişte genel toplamı. Ödeme siparişe
 * bağlı açılır; sonuçta `OrderService::markPaid` siparişi ödendi yapar (ödeme bekleyen
 * sipariş onaylanır), alacak önce bu siparişin borcunu kapatır.
 */
class OrderPaymentLinkService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly PaymentRegistry $payments,
        private readonly OrderService $orders,
        private readonly PaymentService $paymentRows,
    ) {}

    /**
     * Kartla ödenebilecek açık tutar (ana para biriminde); ödenemezse null.
     */
    public function payableAmount(Order $order): ?BigDecimal
    {
        $order->loadMissing('account');

        if ($order->account === null || ! $order->account->isDealer()
            || ! in_array($order->payment_status, [PaymentStatus::Pending, PaymentStatus::Partial], true)
            || ! in_array($order->status, [OrderStatus::Pending, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Completed], true)) {
            return null;
        }

        $debit = $this->ledger->effectiveFor($order, TransactionType::Order);

        if ($debit !== null) {
            $open = $this->ledger->openDebits($order->account_id)[$debit->id] ?? null;

            return $open !== null && $open->isPositive() ? Money::round($open) : null;
        }

        // Ödeme bekleyen sipariş: henüz cari borcu yok, tamamı ödenir.
        return $order->status === OrderStatus::Pending && $order->payment_status === PaymentStatus::Pending
            ? $this->ledger->orderAmount($order, $order->grand_total)
            : null;
    }

    /**
     * Bayinin seçebileceği kart sürücüleri (güvenli ödeme sayfalı).
     *
     * @return array<string, HostedCardGateway>
     */
    public function gateways(?User $user, BigDecimal $amount): array
    {
        return array_filter(
            $this->payments->balanceGateways(PaymentContext::for($user, $amount, Money::base(), PaymentContext::PURPOSE_BALANCE)),
            fn ($gateway) => $gateway instanceof HostedCardGateway,
        );
    }

    /**
     * Yönetici: bayiye ödeme bağlantısını e-postayla gönderir (OrderPaymentLinkSentEvent).
     */
    public function send(Order $order, User $causer): BigDecimal
    {
        $amount = $this->payableAmount($order)
            ?? throw new ShopException(__('Bu siparişin kartla ödenecek açık tutarı yok.'));

        if ($this->gateways($order->user, $amount) === []) {
            throw new ShopException(__('Kartla ödeme alınabilecek bir sanal pos tanımlı değil.'));
        }

        $order->histories()->create([
            'status' => $order->status,
            'note' => __('Kartla ödeme bağlantısı :email adresine gönderildi (:amount).', ['email' => $order->email, 'amount' => Money::format($amount)]),
            'user_id' => $causer->id,
        ]);

        // Ödenmezse yönetici sabah özetinde hatırlatılır (PaymentLinkReminderService).
        $order->forceFill(['payment_link_sent_at' => now()])->save();

        OrderPaymentLinkSentEvent::dispatch($order, $causer, $amount);

        return $amount;
    }

    /**
     * Bayi: siparişin açık tutarı için bekleyen kart ödemesi açar; güvenli ödeme sayfasının adresini döndürür.
     */
    public function start(Order $order, User $user, string $gatewayKey): string
    {
        $payment = DB::transaction(function () use ($order, $user, $gatewayKey): Payment {
            // Eşzamanlı ödeme / yönetici işlemiyle yarışmasın: sipariş, diğer yollarla aynı
            // sırada (önce ödemeleri, sonra kendisi) kilitli yeniden okunur.
            $locked = Order::query()->withoutGlobalScopes()->findOrFail($order->id);
            $this->orders->lockOrder($locked);

            $amount = $this->payableAmount($locked)
                ?? throw new ShopException(__('Bu siparişin ödenecek açık tutarı yok.'));
            $gateway = $this->gateways($user, $amount)[$gatewayKey]
                ?? throw new ShopException(__('Seçilen ödeme yöntemi şu anda kullanılamıyor.'));

            // Sipariş başına tek bekleyen bağlantı ödemesi: aynı yöntem ve tutardaki yeniden
            // kullanılır (ödeme sayfası yeniden açılır), diğerleri kapanır. Böylece eski deneme
            // düzenlemeyi kilitli tutmaz. "İptal" değil "Başarısız" yapılır: bayi eski denemeyi
            // başka sekmede sağlayıcı sayfasında tamamlarsa geç gelen başarılı bildirim yine
            // işlenir (Başarısız → Ödendi); sipariş o arada ödendiyse tutar cariye alacak yazılır.
            $pending = Payment::query()->withoutGlobalScopes()
                ->where('order_id', $locked->id)
                ->where('status', PaymentStatus::Pending)
                ->where('method', '!=', $locked->payment_method)
                ->whereNull('checkout')
                ->get();

            $reusable = $pending->first(fn (Payment $p) => $p->method === $gateway->key() && $p->amount->isEqualTo($amount));

            $pending->reject(fn (Payment $p) => $p->is($reusable))
                ->each(fn (Payment $p) => $this->paymentRows->transition($p, PaymentStatus::Failed, [
                    'failed_reason' => __('Yerine yeni ödeme denemesi açıldı.'),
                ]));

            if ($reusable !== null) {
                $reusable->forceFill(['user_id' => $user->id])->save();
                $reusable->touch();

                return $reusable;
            }

            return Payment::query()->withoutGlobalScopes()->create([
                'account_id' => $locked->account_id,
                'order_id' => $locked->id,
                'method' => $gateway->key(),
                'provider' => $gateway->key(),
                'merchant_oid' => Payment::newReference('K'),
                'amount' => $amount,
                'currency_code' => Money::baseCode(),
                'status' => PaymentStatus::Pending,
                'note' => __('Sipariş ödemesi (kart)'),
                'user_id' => $user->id,
            ]);
        });

        return HostedCardGateway::payUrl($payment);
    }
}
