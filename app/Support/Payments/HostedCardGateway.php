<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Shop\OrderStatus;
use App\Enums\Shop\PaymentStatus;
use App\Events\Shop\UnappliedPaymentReceivedEvent;
use App\Models\Account;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Shop\Basket;
use App\Services\Shop\CardCheckout;
use App\Services\Shop\LedgerService;
use App\Services\Shop\OrderService;
use App\Services\Shop\PaymentService;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sağlayıcının güvenli ödeme sayfasıyla (iFrame / Checkout Form, 3D Secure)
 * çalışan kart sürücüleri için ortak akış:
 *
 * 1. `start()` bekleyen bir ödeme kaydı açar ve müşteriyi imzalı
 *    `/odeme/kart/{ref}` sayfasına yönlendirir (sipariş transaction'ı içinde HTTP yok).
 * 2. `renderPayment()` sağlayıcıdan oturum / token alır ve ödeme sayfasını gösterir.
 * 3. Sağlayıcı bildirimi / dönüşü `complete()` ya da `fail()` ile sonuçlanır:
 *    siparişse sipariş "Ödendi" (OrderService::markPaid), cari tahsilatsa ödeme + cari alacak.
 *
 * Kart bilgisi sistemde tutulmaz.
 */
abstract class HostedCardGateway extends BaseGateway implements AcceptsBalancePayments, HandlesCallbacks, ProvidesInstallments, RefundsPayments
{
    /** Sağlayıcının ödeme sayfasını gösterir (token alıp iFrame ya da yönlendirme). */
    abstract public function renderPayment(Payment $payment, Request $request): Response;

    /** Sürücü ayarlarda açık ve mağaza bilgileri girilmiş mi. */
    abstract protected function configured(): bool;

    public function icon(): string
    {
        return 'creditCard';
    }

    public function available(PaymentContext $context): bool
    {
        return $this->configured();
    }

    /** Yarım kalan kart ödemesi 60 dakika sonra başarısız sayılır. */
    public function pendingTimeout(): ?int
    {
        return 60;
    }

    public function start(Order $order): PaymentStart
    {
        $payment = $order->payments()->create([
            'account_id' => $order->account_id,
            'method' => $this->key(),
            'provider' => $this->key(),
            'merchant_oid' => Payment::newReference('K'),
            'amount' => $order->grand_total,
            'currency_code' => $order->currency_code,
            'status' => PaymentStatus::Pending,
            'user_id' => $order->user_id,
        ]);

        return PaymentStart::redirect(self::payUrl($payment));
    }

    public function startBalancePayment(Account $account, User $user, BigDecimal $amount, array $orderIds = []): PaymentStart
    {
        $payment = DB::transaction(function () use ($account, $user, $amount, $orderIds): Payment {
            $payment = Payment::query()->withoutGlobalScopes()->create([
                'account_id' => $account->id,
                'order_id' => null,
                'method' => $this->key(),
                'provider' => $this->key(),
                'merchant_oid' => Payment::newReference('K'),
                'amount' => Money::round($amount),
                'currency_code' => Money::baseCode(),
                'status' => PaymentStatus::Pending,
                'note' => __('Cari tahsilat (kart)'),
                'user_id' => $user->id,
            ]);

            app(LedgerService::class)->targetOrders($payment, $orderIds);

            return $payment;
        });

        return PaymentStart::redirect(self::payUrl($payment));
    }

    /** İmzalı, 2 saat geçerli ödeme sayfası adresi. */
    public static function payUrl(Payment $payment): string
    {
        return URL::temporarySignedRoute('shop.payment.pay', now()->addHours(2), ['reference' => $payment->merchant_oid]);
    }

    /**
     * Ödeme başarılı (sağlayıcı doğrulandıktan sonra). Aynı ödeme ikinci kez
     * gelirse bir şey yapmaz. Müşterinin ödediği fazlası (taksit / vade farkı) `fee_amount`.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function complete(Payment $payment, BigNumber|string $paidAmount, int $installment, array $payload): void
    {
        $orphan = DB::transaction(function () use ($payment, $paidAmount, $installment, $payload): ?array {
            $payment = Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($payment->id);

            // Yalnız sonuçlanmamış ya da zaman aşımına düşmüş ödeme tamamlanır: iade edilmiş /
            // iptal edilmiş ödemeye gelen yinelenen bildirim onu yeniden açmaz.
            if ($payment === null || ! in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)) {
                return null;
            }

            // Sürücü tutarı doğrular; çekirdek de eksik ödemeyi siparişe uygulamaz (ikinci savunma).
            // Alınan tutar kaydedilir ve cariye işlenir, yönetici farkı tamamlatır ya da iade eder.
            $short = Money::sub($paidAmount, $payment->amount)->isNegative();

            $payment->forceFill([
                'amount' => $short ? Money::round($paidAmount) : $payment->amount,
                'installment' => max(1, $installment),
                'fee_amount' => Money::max(0, Money::sub($paidAmount, $payment->amount)),
                'payload' => [...($payment->payload ?? []), ...$payload],
                'paid_at' => now(),
            ])->save();

            $order = $payment->order_id !== null ? Order::query()->withoutGlobalScopes()->find($payment->order_id) : null;
            $shortReason = __('ödenen tutar beklenenden az');

            if ($short && $order !== null) {
                app(OrderService::class)->markUnapplied($order, $payment, $shortReason);

                return null;
            }

            // Kart ekranıyla ödenen sipariş ödeme alınınca açılır.
            if ($order === null && $payment->checkout !== null) {
                $order = $short ? null : app(CardCheckout::class)->place($payment);

                if ($order === null) {
                    return $this->settleWithoutOrder($payment, $short ? $shortReason : __('ödeme alındı ama sipariş oluşturulamadı'));
                }
            }

            if ($order !== null) {
                app(OrderService::class)->markPaid($order, null, $installment > 1
                    ? __('Kartla ödendi (:method, :count taksit).', ['method' => $this->label(), 'count' => $installment])
                    : __('Kartla ödendi (:method).', ['method' => $this->label()]), $payment);

                return null;
            }

            app(PaymentService::class)->transition($payment, PaymentStatus::Paid);
            app(LedgerService::class)->recordPayment($payment);

            return null;
        }, 3);

        if ($orphan !== null) {
            UnappliedPaymentReceivedEvent::dispatch(null, $orphan['payment'], $orphan['reason']);
        }
    }

    /**
     * Sipariş açılamadı (stok tükendi, tutar eksik): para kaybolmaz. Ödeme "ödendi" olur,
     * hesabı varsa cariye alacak yazılır; yöneticiye bildirilir (commit'ten sonra).
     *
     * @return array{payment: Payment, reason: string}
     */
    private function settleWithoutOrder(Payment $payment, string $reason): array
    {
        app(PaymentService::class)->transition($payment, PaymentStatus::Paid, [
            'failed_reason' => __('Ödeme alındı ama sipariş oluşturulamadı (:reason).', ['reason' => $reason]),
        ]);

        if ($payment->account_id !== null) {
            app(LedgerService::class)->recordPayment($payment);
        }

        return ['payment' => $payment, 'reason' => $reason];
    }

    /**
     * Ödeme başarısız: sipariş ödemesiyse sipariş "Ödeme Başarısız" (stok geri).
     *
     * @param  array<string, mixed>  $payload
     */
    protected function fail(Payment $payment, string $reason, array $payload = []): void
    {
        // complete() gibi kilitli: aynı anda gelen başarı bildirimi ödenmiş ödemeyi başarısıza çekmesin.
        DB::transaction(function () use ($payment, $reason, $payload) {
            $payment = Payment::query()->withoutGlobalScopes()->lockForUpdate()->find($payment->id);

            if ($payment === null || $payment->status !== PaymentStatus::Pending) {
                return;
            }

            $payment->forceFill(['payload' => [...($payment->payload ?? []), ...$payload]])->save();
            $order = $payment->order_id !== null ? Order::query()->withoutGlobalScopes()->find($payment->order_id) : null;

            // Sipariş yalnız kendi ödeme yöntemindeki ödeme başarısız olunca kapanır; ödeme
            // bağlantısıyla (başka yöntemle) denenen kart ödemesinin başarısızlığı siparişe dokunmaz.
            if ($order !== null && $order->status === OrderStatus::Pending && $order->payment_method === $payment->method) {
                app(OrderService::class)->markPaymentFailed($order, $reason);

                return;
            }

            app(PaymentService::class)->transition($payment, PaymentStatus::Failed, ['failed_reason' => $reason]);
        }, 3);
    }

    /**
     * Müşterinin döneceği sayfa: siparişin sayfası (bayi / vitrin) ya da Cari Hesabım.
     */
    protected function finish(?Payment $payment): RedirectResponse
    {
        if ($payment === null) {
            return redirect()->route('home')->with('toast', ['type' => 'error', 'message' => __('Ödeme bulunamadı.')]);
        }

        $payment->refresh();
        $order = $payment->order_id !== null ? Order::query()->withoutGlobalScopes()->find($payment->order_id) : null;

        if ($payment->checkout !== null) {
            return $this->finishCheckout($payment, $order);
        }

        $target = $order !== null ? $order->customerUrl() : route('app.shop.payments.index');

        $toast = match ($payment->status) {
            PaymentStatus::Paid => ['type' => 'success', 'message' => $order !== null ? __('Ödemeniz alındı. Sipariş numaranız: :number', ['number' => $order->number]) : __('Ödemeniz alındı ve carinize işlendi.')],
            PaymentStatus::Pending => ['type' => 'info', 'message' => __('Ödemeniz işleniyor; birkaç dakika içinde sonuçlanacak.')],
            default => ['type' => 'error', 'message' => $payment->failed_reason
                ? __('Ödeme tamamlanamadı: :reason', ['reason' => $payment->failed_reason])
                : __('Ödeme tamamlanamadı.')],
        };

        return redirect()->to($target)->with('toast', $toast);
    }

    /**
     * Kart ekranıyla ödenen sipariş: ödendiyse siparişin sayfası (sepet boşalır), ödenmediyse
     * sipariş hiç açılmadığı için ödeme formu (sepet duruyor).
     */
    private function finishCheckout(Payment $payment, ?Order $order): RedirectResponse
    {
        if ($payment->status === PaymentStatus::Paid) {
            Basket::cart()->clear();
            CardCheckout::forgetForm();

            return $order !== null
                ? redirect()->to($order->customerUrl())->with('toast', ['type' => 'success', 'message' => __('Ödemeniz alındı. Sipariş numaranız: :number', ['number' => $order->number])])
                : redirect()->to(CardCheckout::backUrl($payment))->with('toast', ['type' => 'warning', 'message' => __('Ödemeniz alındı ancak sipariş oluşturulamadı; en kısa sürede sizinle iletişime geçeceğiz.')]);
        }

        return redirect()->to(CardCheckout::backUrl($payment))->with('toast', $payment->status === PaymentStatus::Pending
            ? ['type' => 'info', 'message' => __('Ödemeniz işleniyor; birkaç dakika içinde sonuçlanacak.')]
            : ['type' => 'error', 'message' => $payment->failed_reason
                ? __('Ödeme tamamlanamadı: :reason', ['reason' => $payment->failed_reason])
                : __('Ödeme tamamlanamadı.')]);
    }

    /**
     * Sağlayıcıya gönderilecek alıcı bilgisi (veri; arayüz metni değil, çevrilmez): siparişten (fatura adresi) ya da
     * cari tahsilatta ödemeyi başlatan kullanıcı / hesaptan.
     *
     * @return array{name: string, email: string, phone: string, address: string, city: string, description: string}
     */
    protected function buyer(Payment $payment): array
    {
        $order = $payment->order_id !== null ? Order::query()->withoutGlobalScopes()->find($payment->order_id) : null;

        if ($order !== null) {
            $billing = (array) $order->billing_address;

            return [
                'name' => (string) ($billing['name'] ?? $order->customer_name),
                'email' => (string) $order->email,
                'phone' => (string) ($order->phone ?: '05000000000'),
                'address' => trim(($billing['address'] ?? '').' '.($billing['district'] ?? '').' '.($billing['city'] ?? '')) ?: 'Türkiye',
                'city' => (string) ($billing['city'] ?? 'İstanbul'),
                'description' => "Sipariş {$order->number}",
            ];
        }

        if ($payment->checkout !== null) {
            $data = (array) ($payment->checkout['data'] ?? []);
            $billing = (array) ($data['billing'] ?? []);

            return [
                'name' => (string) ($billing['name'] ?? 'Müşteri'),
                'email' => (string) ($data['email'] ?? ''),
                'phone' => (string) (($data['phone'] ?? '') ?: '05000000000'),
                'address' => trim(($billing['address'] ?? '').' '.($billing['district'] ?? '').' '.($billing['city'] ?? '')) ?: 'Türkiye',
                'city' => (string) ($billing['city'] ?? 'İstanbul'),
                'description' => 'Sipariş ödemesi',
            ];
        }

        $user = $payment->user_id !== null ? User::query()->find($payment->user_id) : null;
        $account = $payment->account_id !== null ? Account::query()->find($payment->account_id) : null;

        return [
            'name' => (string) ($user?->name ?? $account?->title ?? 'Müşteri'),
            'email' => (string) ($user?->email ?? $account?->invoice_email ?? 'musteri@example.com'),
            'phone' => '05000000000',
            'address' => 'Türkiye',
            'city' => 'İstanbul',
            'description' => 'Cari tahsilat'.($account?->title ? " — {$account->title}" : ''),
        ];
    }

    protected function paymentByReference(?string $reference): ?Payment
    {
        return $reference ? Payment::query()->withoutGlobalScopes()->where('merchant_oid', $reference)->first() : null;
    }
}
