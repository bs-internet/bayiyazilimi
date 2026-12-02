<?php

declare(strict_types=1);

namespace App\Services\Shop;

use App\Enums\Shop\LimitAction;
use App\Enums\Shop\OrderStatus;
use App\Enums\Shop\PaymentNotificationStatus;
use App\Enums\Shop\PaymentStatus;
use App\Enums\Shop\RefundStatus;
use App\Enums\Shop\ShippingPayer;
use App\Enums\Shop\TransactionType;
use App\Events\Shop\OrderInvoicedEvent;
use App\Events\Shop\OrderPaidEvent;
use App\Events\Shop\OrderPaymentStatusChangedEvent;
use App\Events\Shop\OrderPlacedEvent;
use App\Events\Shop\OrderStatusChangedEvent;
use App\Events\Shop\OrderUpdatedEvent;
use App\Events\Shop\StockReservationExpiredEvent;
use App\Events\Shop\UnappliedPaymentReceivedEvent;
use App\Exceptions\Shop\ShopException;
use App\Models\Account;
use App\Models\Carrier;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentNotification;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Ledger\CreditTerms;
use App\Support\Money;
use App\Support\Payments\Gateways\OnAccountGateway;
use App\Support\Payments\PaymentContext;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\PaymentMethods;
use App\Support\Payments\PaymentRegistry;
use App\Support\Shop\Campaigns\CampaignUsages;
use App\Support\Shop\CheckoutGuard;
use App\Support\Shop\ShippingTerms;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderService
{
    public function __construct(
        private readonly OrderStockService $stock,
        private readonly CurrencyManager $currencies,
        private readonly PaymentRegistry $payments,
        private readonly LedgerService $ledger,
        private readonly PaymentService $paymentRows,
    ) {}

    /**
     * Sepetten sipariş oluşturur.
     *
     * @param  array<string, mixed>  $data  doğrulanmış ödeme formu
     */
    public function placeFromCart(Basket $cart, array $data, ?User $user, Currency $currency, ?string $ip = null): Order
    {
        return $this->guarded($data, fn (): Order => $this->placeCart($cart, $data, $user, $currency, $ip));
    }

    /**
     * Sepetten sipariş oluşturmadan son hali: aynı denetimler (stok, adet, kargo, kampanya,
     * ödeme farkı, ekrandaki tutar) ve aynı hesap; kayıt yapılmaz, stok düşülmez, sepet
     * boşalmaz. Dönen sipariş kaydedilmemiştir (satırları ve kargosu yüklüdür).
     * Kart ekranıyla ödenecek sipariş ödeme alınana kadar böyle gösterilir (CardCheckout).
     *
     * @param  array<string, mixed>  $data  doğrulanmış ödeme formu
     */
    public function previewFromCart(Basket $cart, array $data, ?User $user, Currency $currency, ?string $ip = null): Order
    {
        try {
            $this->placeCart($cart, $data, $user, $currency, $ip, dryRun: true);
        } catch (OrderPreview $preview) {
            // Geri alınan kayıt: yanlışlıkla kaydedilmesin, numarası gösterilmesin.
            $preview->order->exists = false;

            return $preview->order;
        }

        throw new \LogicException('Sipariş önizlemesi üretilemedi.');
    }

    /**
     * Kart ekranında ödemesi alınmış siparişi açar: sürücünün `start()`'ı çağrılmaz,
     * ödeme kaydı siparişe bağlanır (ödendi işaretlemesini çağıran yapar).
     *
     * @param  array<string, mixed>  $data
     */
    public function placeFromCartWithPayment(Basket $cart, array $data, ?User $user, Currency $currency, Payment $payment, ?string $ip = null): Order
    {
        return $this->placeCart($cart, $data, $user, $currency, $ip, payment: $payment);
    }

    /**
     * Ödeme anahtarı tek kullanımlıktır (çift gönderim iki sipariş açmaz);
     * sipariş oluşmazsa anahtar bırakılır.
     *
     * @param  array<string, mixed>  $data
     * @param  callable(): Order  $place
     */
    private function guarded(array $data, callable $place): Order
    {
        $token = isset($data['checkout_token']) ? (string) $data['checkout_token'] : null;
        CheckoutGuard::claim($token);

        try {
            return $place();
        } catch (\Throwable $e) {
            CheckoutGuard::release($token);

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function placeCart(Basket $cart, array $data, ?User $user, Currency $currency, ?string $ip, ?Payment $payment = null, bool $dryRun = false): Order
    {
        $lines = $cart->lines($currency);

        if ($lines->isEmpty()) {
            throw new ShopException(__('Sepetiniz boş.'));
        }

        foreach ($lines as $line) {
            $product = $line['product'];

            if (! $product->sale_mode->allowsCart() || ! $product->price->isPositive()) {
                throw new ShopException(__(':name ürünü yalnızca teklif ile satılmaktadır. Lütfen sepetten çıkarıp teklif isteyin.', ['name' => $product->name]));
            }

            // Adet sınırları sipariş anında da denetlenir (sepete ekleyen her yol denetlemese de).
            if (empty($line['gift']) && $line['quantity'] < $product->min_qty) {
                throw new ShopException(__(':name için en az :min_qty adet sipariş verilebilir.', ['name' => $product->name, 'min_qty' => $product->min_qty]));
            }

            if (empty($line['gift']) && $product->max_qty && $line['quantity'] > $product->max_qty) {
                throw new ShopException(__(':name için en fazla :max_qty adet sipariş verilebilir.', ['name' => $product->name, 'max_qty' => $product->max_qty]));
            }
        }

        $carrier = null;
        if (! empty($data['carrier_id'])) {
            $carrier = Carrier::query()->active()->with('rates')->find($data['carrier_id']);

            if ($carrier === null) {
                throw new ShopException(__('Seçilen kargo firması kullanılamıyor.'));
            }
        }

        // Kampanyalar ödeme bilgisini (e-posta, ödeme yöntemi, il) görerek yeniden hesaplanır.
        $cart->useCheckout(
            $data['email'] ?? $user?->email,
            $data['payment_method'] ?? null,
            $data['shipping']['city'] ?? $data['billing']['city'] ?? null,
        );
        // Kargo kuralı siparişi verenin hesabından (bayi → grup → genel; vitrin müşterisi kuralı).
        $totals = $cart->totals($currency, $carrier, ShippingTerms::forUser($user));
        $campaignResult = $cart->campaign();
        $campaignContext = $cart->campaignContext();
        $campaign = $campaignResult?->campaign;
        $gateway = $this->gatewayFor($data['payment_method'] ?? null, $user, $totals['total'], $currency);

        $order = DB::transaction(function () use ($lines, $totals, $data, $user, $currency, $ip, $campaign, $campaignResult, $campaignContext, $gateway, $payment, $dryRun) {
            $this->lockAndCheckStock($lines);

            $order = $this->newOrder($data, $user, $currency, $ip);
            $order->fill([
                'campaign_id' => $campaign?->id,
                'campaign_name' => $campaignResult?->name(),
                'carrier_id' => $totals['carrier']?->id,
                'cargo_company' => $totals['carrier']?->name,
                'total_desi' => $totals['desi'],
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount'],
                'tax_total' => $totals['tax'],
                'shipping_total' => $totals['shipping'],
                'shipping_payer' => $totals['shipping_payer'],
                'grand_total' => $totals['total'],
            ])->save();

            foreach ($lines as $line) {
                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'sku' => $line['product']->sku,
                    'name' => $line['product']->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_net'],
                    'discount_amount' => $line['discount'],
                    'campaign' => $line['campaign'],
                    'tax_rate' => $line['tax_rate'],
                    'tax_amount' => $line['line_tax'],
                    'line_total' => $line['line_gross'],
                ]);
            }

            // Kullanım limiti: kampanya kilitlenip yeniden denetlenir, kullanım yazılır.
            if (! $dryRun && $campaignResult !== null && $campaignContext !== null) {
                app(CampaignUsages::class)->claim($campaignResult, $campaignContext, $order);
            }

            $this->applyPaymentAdjustment($order, $gateway, $user, $currency);

            // Müşterinin ekranda gördüğü tutar değiştiyse (fiyat, kur, kampanya, il) sipariş açılmaz.
            CheckoutGuard::confirmTotal($data['expected_total'] ?? null, $order->grand_total, $currency->code);

            if ($dryRun) {
                // Hiçbir şey kaydedilmez: transaction geri alınır, sipariş bellekte döner.
                throw new OrderPreview($order->load('items', 'carrier'));
            }

            $this->afterPlaced($order, $gateway, payment: $payment);

            return $order;
        });

        $cart->clear();

        OrderPlacedEvent::dispatch($order);

        return $order;
    }

    /**
     * Onaylanmış tekliften sipariş oluşturur (teklif fiyatları ve para birimiyle).
     *
     * @param  array<string, mixed>  $data
     */
    public function placeFromQuote(Quote $quote, array $data, ?User $user, ?string $ip = null): Order
    {
        return $this->guarded($data, fn (): Order => $this->placeQuote($quote, $data, $user, $ip));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function placeQuote(Quote $quote, array $data, ?User $user, ?string $ip): Order
    {
        if (! $quote->canBeOrdered()) {
            throw new ShopException(__('Bu teklif siparişe dönüştürülemez (onaylı değil, süresi dolmuş veya zaten sipariş edilmiş).'));
        }

        $currency = $this->currencies->find($quote->currency_code) ?? $this->currencies->base();
        $gateway = $this->gatewayFor($data['payment_method'] ?? null, $user, $quote->grand_total, $currency);

        $order = DB::transaction(function () use ($quote, $data, $user, $currency, $ip, $gateway) {
            // Çift tıklama / iki sekme: teklif kilitli yeniden okunur, ikinci istek siparişe dönmüş teklifi görür.
            $locked = Quote::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($quote->id);
            $quote->setRawAttributes($locked->getAttributes(), true);

            if (! $quote->canBeOrdered()) {
                throw new ShopException(__('Bu teklif siparişe dönüştürülemez (onaylı değil, süresi dolmuş veya zaten sipariş edilmiş).'));
            }

            $quote->loadMissing('items');

            $order = $this->newOrder($data, $user, $currency, $ip);
            $order->fill([
                'quote_id' => $quote->id,
                'exchange_rate' => $quote->exchange_rate,
                'subtotal' => $quote->subtotal,
                'tax_total' => $quote->tax_total,
                'shipping_total' => $quote->shipping_total,
                // Teklifin kargosunu yönetici yazar. Teklifte kargo ücreti varsa toplama girmiştir:
                // sipariş alıcı ödemeli işaretlenmez (bayi kargoyu iki kez ödemesin). Ücret yoksa
                // alıcı ödemeli bayide sipariş de alıcı ödemelidir.
                'shipping_payer' => ! Money::decimal($quote->shipping_total)->isPositive()
                    && ShippingTerms::forUser($user)->payer === ShippingPayer::Receiver ? ShippingPayer::Receiver : ShippingPayer::Buyer,
                'grand_total' => $quote->grand_total,
            ])->save();

            foreach ($quote->items as $item) {
                $line = Money::line($item->unit_price, $item->quantity, $item->tax_rate);

                $order->items()->create([
                    'product_id' => $item->product_id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'tax_rate' => $item->tax_rate,
                    'tax_amount' => $line['tax'],
                    'line_total' => $line['gross'],
                ]);
            }

            app(QuoteService::class)->markOrdered($quote, $order);
            $this->applyPaymentAdjustment($order, $gateway, $user, $currency);
            CheckoutGuard::confirmTotal($data['expected_total'] ?? null, $order->grand_total, $currency->code);

            $this->afterPlaced($order, $gateway, __('Teklif :number üzerinden oluşturuldu.', ['number' => $quote->number]));

            return $order;
        });

        OrderPlacedEvent::dispatch($order);

        return $order;
    }

    /**
     * Dış satış kanalından gelen sipariş (pazaryeri vb.). Satış fiyatını kanal
     * belirlemiştir: satırlar KDV dahil birim fiyatla gelir, sepet / kampanya /
     * ödeme farkı hesabı yapılmaz; KDV ürünün oranıyla fiyatın içinden ayrılır.
     * Sipariş verilen hesaba yazılır, stok her sipariş gibi düşülür (kanal zaten
     * sattığı için eksik stok siparişi durdurmaz). Ödeme yöntemi kanalın kendi
     * sürücüsüdür (ödeme sayfasında sunulmaz); siparişin durumunu `start()` belirler.
     *
     * @param  list<array{product: Product, quantity: int, unit_gross: BigNumber|int|string}>  $lines
     * @param  array{customer_name: string, email: string, phone: string, billing: array<string, mixed>, shipping: array<string, mixed>, customer_note?: ?string, cargo_company?: ?string, tracking_number?: ?string, note?: ?string}  $data
     */
    public function placeExternal(array $lines, array $data, Account $account, string $paymentMethod): Order
    {
        if ($lines === []) {
            throw new ShopException(__('Siparişte ürün yok.'));
        }

        $gateway = $this->payments->get($paymentMethod)
            ?? throw new ShopException(__('Ödeme yöntemi bulunamadı: :method.', ['method' => $paymentMethod]));
        $currency = $this->currencies->base();

        $order = DB::transaction(function () use ($lines, $data, $account, $paymentMethod, $gateway, $currency) {
            $order = $this->newOrder([
                ...$data,
                'payment_method' => $paymentMethod,
                'same_address' => false,
            ], null, $currency, null);

            $order->fill([
                'customer_name' => $data['customer_name'],
                'account_id' => $account->id,
                'warehouse_id' => self::warehouseFor($account->id),
                'customer_note' => $data['customer_note'] ?? null,
                'cargo_company' => $data['cargo_company'] ?? null,
                'tracking_number' => $data['tracking_number'] ?? null,
            ])->save();

            $net = [];
            $tax = [];
            $gross = [];

            foreach ($lines as $line) {
                $product = $line['product'];
                $rate = Money::decimal($product->tax_rate);
                $lineGross = Money::times($line['unit_gross'], $line['quantity']);
                // KDV fiyatın içinden: brüt / (1 + oran); kuruş farkı KDV'de kalır, brüt aynen korunur.
                $lineNet = Money::div($lineGross, Money::add(1, Money::div($rate, 100, 6)));
                $lineTax = Money::sub($lineGross, $lineNet);

                $order->items()->create([
                    'product_id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => Money::div($lineNet, $line['quantity'], 4),
                    'tax_rate' => $rate,
                    'tax_amount' => $lineTax,
                    'line_total' => $lineGross,
                ]);

                $net[] = $lineNet;
                $tax[] = $lineTax;
                $gross[] = $lineGross;
            }

            $order->fill([
                'subtotal' => Money::add(...$net),
                'tax_total' => Money::add(...$tax),
                'grand_total' => Money::add(...$gross),
            ])->save();

            $this->afterPlaced($order, $gateway, $data['note'] ?? null);

            return $order;
        });

        OrderPlacedEvent::dispatch($order);

        return $order;
    }

    /**
     * Ödeme alındı (ödeme sağlayıcısı bildirimi, yöneticinin havale onayı ya da
     * onaylanan havale bildirimi). Ödeme kaydı verilmezse siparişin yöntemiyle,
     * sipariş tutarında bir kayıt yazılır; tüm ödemeler `payments` tablosunda toplanır.
     */
    public function markPaid(Order $order, ?User $causer = null, ?string $note = null, ?Payment $payment = null): void
    {
        /** @var array{kind: 'paid'|'unapplied', payment: Payment, reason?: string}|null $result */
        $result = DB::transaction(function () use ($order, $causer, $note, $payment): ?array {
            // Eşzamanlı iki "ödendi" (sağlayıcı bildirimi + dönüş, çift onay) bir kez işlensin.
            $this->lockOrder($order);

            // Siparişe uygulanamayan ödeme: sipariş başka ödemeyle zaten ödenmiş ya da
            // iptal edilmiş; sağlayıcıdan gelen (yönetici işlemi olmayan) gecikmiş ödeme
            // başarısız (zaman aşımına uğramış) siparişi de yeniden açmaz. Para kaybolmaz:
            // ödeme "ödendi" olur, cariye alacak yazılır, yöneticiye bildirilir.
            $unapplied = match (true) {
                $order->payment_status === PaymentStatus::Paid => __('sipariş zaten ödenmiş'),
                $order->status === OrderStatus::Cancelled => __('sipariş iptal edilmiş'),
                $order->status === OrderStatus::Failed && $causer === null && $payment !== null => __('sipariş ödeme zaman aşımıyla kapanmış'),
                default => null,
            };

            if ($unapplied !== null) {
                if ($payment === null || $payment->status === PaymentStatus::Paid) {
                    return null;
                }

                $this->recordUnappliedPayment($order, $payment, $unapplied);

                return ['kind' => 'unapplied', 'payment' => $payment, 'reason' => $unapplied];
            }

            // Başarısız siparişin teklifi serbest kalmıştı: yönetici ödendi yapınca yeniden bağlanır
            // (teklif bu arada başka siparişe dönüştüyse işlem durur).
            if ($order->status === OrderStatus::Failed) {
                QuoteService::orderReopened($order);
            }

            // Yalnız siparişin kendi yöntemindeki bekleyen ödeme: ödeme bağlantısıyla açılmış
            // (başka yöntemdeki) kart ödemesi elle onayda "ödendi" sayılmaz.
            $payment ??= $order->payments()->where('status', PaymentStatus::Pending)->where('method', $order->payment_method)->latest()->first();

            if ($payment === null) {
                $payment = $order->payments()->create([
                    'account_id' => $order->account_id,
                    'method' => $order->payment_method,
                    'provider' => 'manual',
                    'merchant_oid' => Payment::newReference(),
                    'amount' => $order->grand_total,
                    'currency_code' => $order->currency_code,
                    'status' => PaymentStatus::Pending,
                    'user_id' => $causer?->id,
                ]);
            }

            $this->paymentRows->transition($payment, PaymentStatus::Paid, [
                'paid_at' => $payment->paid_at ?? now(),
                'account_id' => $payment->account_id ?? $order->account_id,
                'order_id' => $order->id,
            ]);

            $order->payment_status->assertTransition(PaymentStatus::Paid);
            $order->forceFill([
                'payment_status' => PaymentStatus::Paid,
                'paid_at' => now(),
                'status' => in_array($order->status, [OrderStatus::Pending, OrderStatus::Failed], true)
                    ? OrderStatus::Processing
                    : $order->status,
            ])->save();

            $this->stock->deductForOrder($order);

            // Cari: kesinleşen siparişin borcu, ardından ödemenin alacağı.
            $this->ledger->syncOrder($order, $causer);
            $this->ledger->recordPayment($payment);

            $order->histories()->create([
                'status' => $order->status,
                'note' => $note ?? __('Ödeme alındı.'),
                'notify_customer' => true,
                'user_id' => $causer?->id,
            ]);

            return ['kind' => 'paid', 'payment' => $payment];
        });

        if ($result === null) {
            return;
        }

        if ($result['kind'] === 'paid') {
            OrderPaidEvent::dispatch($order->fresh(), $causer);

            return;
        }

        UnappliedPaymentReceivedEvent::dispatch($order->fresh(), $result['payment']->fresh(), $result['reason'] ?? '');
    }

    /**
     * Sağlayıcıdan gelen ödeme siparişe uygulanmaz (ör. ödenen tutar eksik): ödeme
     * "ödendi" olur, cariye alacak yazılır, sipariş durumu değişmez; yöneticiye bildirilir.
     */
    public function markUnapplied(Order $order, Payment $payment, string $reason): void
    {
        $applied = DB::transaction(function () use ($order, $payment, $reason): bool {
            $this->lockOrder($order);
            $payment->refresh();

            if ($payment->status === PaymentStatus::Paid) {
                return false;
            }

            $this->recordUnappliedPayment($order, $payment, $reason);

            return true;
        });

        if ($applied) {
            UnappliedPaymentReceivedEvent::dispatch($order->fresh(), $payment->fresh(), $reason);
        }
    }

    /**
     * Siparişe uygulanamayan ödeme (kilitli sipariş transaction'ı içinde): ödeme
     * "ödendi" olur ve cariye alacak yazılır (hesabı varsa); sipariş durumu ve
     * stok değişmez. Yönetici siparişi yeniden açar ya da ödemeyi iade eder.
     */
    private function recordUnappliedPayment(Order $order, Payment $payment, string $reason): void
    {
        $this->paymentRows->transition($payment, PaymentStatus::Paid, [
            'paid_at' => $payment->paid_at ?? now(),
            'account_id' => $payment->account_id ?? $order->account_id,
            'order_id' => $order->id,
        ]);

        $this->ledger->recordPayment($payment);

        $order->histories()->create([
            'status' => $order->status,
            'note' => Str::limit(__(':amount :currency tutarında ödeme alındı ancak siparişe uygulanmadı (:reason). Tutar :target; siparişi yeniden açın ya da ödemeyi iade edin.', [
                'amount' => Money::number($payment->amount),
                'currency' => $payment->currency_code,
                'reason' => $reason,
                'target' => $order->account_id !== null ? __('cariye alacak olarak işlendi') : __('müşteriye iade edilmeli'),
            ]), 250),
        ]);
    }

    /**
     * Ödeme başarısız (sağlayıcı bildirimi ya da zaman aşımı). Yalnız ödeme
     * bekleyen sipariş "Ödeme Başarısız" olur ve stoğu geri eklenir; sipariş bu
     * arada ödenmiş ya da yönetici tarafından ilerletilmişse yalnız bekleyen
     * ödeme kayıtları başarısız sayılır.
     */
    public function markPaymentFailed(Order $order, string $reason, ?User $causer = null): void
    {
        if ($order->payment_status === PaymentStatus::Paid) {
            return;
        }

        $previous = null;

        DB::transaction(function () use ($order, $reason, $causer, &$previous) {
            // Aynı anda gelen "ödendi" bildirimi ya da yönetici işlemi kilit altında görülür.
            $this->lockOrder($order);

            if ($order->payment_status === PaymentStatus::Paid) {
                return;
            }

            $this->paymentRows->failPending($order, $reason);

            if ($order->status !== OrderStatus::Pending) {
                return;
            }

            $previous = [$order->payment_status, $order->status];

            // Ödemesi başarısız sipariş stok tutmaz; yönetici ödendi işaretlerse markPaid tekrar düşer.
            $this->stock->restoreForOrder($order);

            $order->payment_status->assertTransition(PaymentStatus::Failed);
            $order->forceFill([
                'payment_status' => PaymentStatus::Failed,
                'status' => OrderStatus::Failed,
            ])->save();

            $this->releaseQuoteOfFailedOrder($order);

            $order->histories()->create([
                'status' => OrderStatus::Failed,
                'note' => Str::limit(__('Ödeme başarısız: :reason', ['reason' => $reason]), 250),
                'user_id' => $causer?->id,
            ]);
        }, 3);

        if ($previous !== null) {
            OrderPaymentStatusChangedEvent::dispatch($order->fresh(), $previous[0], $previous[1], $causer, $reason);
        }
    }

    /** Ödemesi alınamayan siparişin teklifi müşteri tarafından yeniden ödenebilir. */
    private function releaseQuoteOfFailedOrder(Order $order): void
    {
        QuoteService::orderCancelled($order, __('Sipariş :number ödemesi alınamadı; teklif yeniden ödenebilir.', ['number' => $order->number]));
    }

    /**
     * Stok rezervasyonunun süresi doldu (`stock_reservation_days`): stok sipariş
     * anında düşüldüğü için ödemesi gelmeyen (havale) ya da onayı verilmeyen
     * (vadeli, limit aşımı) sipariş stoğu süresiz tutmasın.
     *
     * - Ödeme bekleyen → "Ödeme Başarısız" (kart zaman aşımıyla aynı sonuç).
     * - Onay bekleyen  → "İptal Edildi".
     *
     * İncelenmeyi bekleyen havale bildirimi varsa dokunulmaz. Kilit altında güncel
     * durum yeniden denetlenir; sipariş bu arada ilerlediyse false döner.
     */
    public function releaseReservation(Order $order, int $days): bool
    {
        $previous = $order->status;

        $released = DB::transaction(function () use ($order, $days, &$previous): bool {
            $this->lockOrder($order);

            $previous = $order->status;
            $awaitingPayment = $order->status === OrderStatus::Pending && $order->payment_status === PaymentStatus::Pending;

            if (! $awaitingPayment && $order->status !== OrderStatus::AwaitingApproval) {
                return false;
            }

            $notified = PaymentNotification::query()->where('order_id', $order->id)
                ->where('status', PaymentNotificationStatus::Pending)->exists();

            if ($notified) {
                return false;
            }

            $note = $awaitingPayment
                ? __('Ödeme :days gün içinde gelmediği için sipariş kapatıldı; ayrılan stok serbest bırakıldı.', ['days' => $days])
                : __('Sipariş :days gün içinde onaylanmadığı için iptal edildi; ayrılan stok serbest bırakıldı.', ['days' => $days]);

            $this->stock->restoreForOrder($order);

            if ($awaitingPayment) {
                $this->paymentRows->failPending($order, $note);

                $order->payment_status->assertTransition(PaymentStatus::Failed);
                $order->forceFill(['status' => OrderStatus::Failed, 'payment_status' => PaymentStatus::Failed])->save();
                $this->releaseQuoteOfFailedOrder($order);
            } else {
                // Onaylanmamış vadeli sipariş cariye yazılmamıştır; ters kayıt gerekmez.
                $order->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()])->save();
                QuoteService::orderCancelled($order);
            }

            $order->histories()->create([
                'status' => $order->status,
                'note' => Str::limit($note, 250),
                'notify_customer' => true,
            ]);

            return true;
        });

        if ($released) {
            StockReservationExpiredEvent::dispatch($order->fresh(), $previous, $days);
        }

        return $released;
    }

    /**
     * Yönetici durum değişikliği. Geçiş kuralı (OrderStatus::canTransitionTo)
     * kilit altında, güncel durum üzerinden denetlenir; aynı durum yeniden
     * seçilirse yalnız not / kargo bilgisi güncellenir.
     *
     * @param  array{note?: ?string, notify?: bool, cargo_company?: ?string, carrier_id?: ?string, tracking_number?: ?string}  $data
     */
    public function changeStatus(Order $order, OrderStatus $status, array $data, User $causer): void
    {
        $previous = $order->status;

        DB::transaction(function () use ($order, $status, $data, $causer, &$previous) {
            // Stok düşüm / iade bayrağı güncel okunsun (ödeme bildirimiyle çakışmasın).
            $this->lockOrder($order);

            $previous = $order->status;
            $changed = $previous !== $status;

            if ($changed) {
                $this->guardTransition($order, $previous, $status);
            }

            $fill = ['status' => $status];

            if (array_key_exists('cargo_company', $data)) {
                $fill['cargo_company'] = $data['cargo_company'];
            }

            if (array_key_exists('carrier_id', $data)) {
                $fill['carrier_id'] = $data['carrier_id'];
            }

            if (array_key_exists('tracking_number', $data)) {
                $fill['tracking_number'] = $data['tracking_number'];
            }

            if ($status === OrderStatus::Shipped && $order->shipped_at === null) {
                $fill['shipped_at'] = now();
            }

            if ($changed && $status === OrderStatus::Cancelled) {
                $fill['cancelled_at'] = now();
                $this->stock->restoreForOrder($order, $causer);
            }

            if ($changed && $previous === OrderStatus::Cancelled) {
                // Yeniden açılan sipariş: iptal izi temizlenir, teklifi yeniden bağlanır.
                $fill['cancelled_at'] = null;
                QuoteService::orderReopened($order);
            }

            if ($changed && $previous === OrderStatus::AwaitingApproval && $status === OrderStatus::Processing) {
                $fill['due_date'] = $this->approveOnAccount($order);
            }

            // İptal edilmiş siparişi yeniden açarken stok yetmiyorsa işlem durur (ön siparişe açık ürünler hariç).
            if ($status->holdsStock() && ! $order->stock_deducted) {
                $this->stock->deductForOrder($order, allowShortage: false);
            }

            $order->forceFill($fill)->save();

            // Cari: Hazırlanıyor / Kargoda / Tamamlandı → borç; İptal → borcun ters kaydı.
            $this->ledger->syncOrder($order, $causer);

            // Ödenmemiş sipariş iptal edildi: teklifi yeniden ödenebilir olur (aynı transaction).
            if ($changed && $status === OrderStatus::Cancelled && $order->payment_status !== PaymentStatus::Paid) {
                QuoteService::orderCancelled($order);
            }

            $order->histories()->create([
                'status' => $status,
                'note' => $data['note'] ?? null,
                'notify_customer' => (bool) ($data['notify'] ?? false),
                'user_id' => $causer->id,
            ]);

            // Ödemesi alınmış sipariş iptal edildi: borç ters kayıtla kapandı, ödeme duruyor.
            // Hesaplı müşteride tutar cari alacak olarak kalır; misafirde iade edilmelidir.
            if ($changed && $status === OrderStatus::Cancelled && in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::Partial], true)) {
                $order->histories()->create([
                    'status' => $status,
                    'note' => $order->account_id !== null
                        ? __('Ödemesi alınmış sipariş iptal edildi; ödeme müşterinin carisinde alacak olarak kaldı.')
                        : __('Ödemesi alınmış sipariş iptal edildi; ödeme müşteriye iade edilmeli (Ödeme durumu → İade Edildi).'),
                    'user_id' => $causer->id,
                ]);
            }
        });

        OrderStatusChangedEvent::dispatch($order->fresh(), $previous, $causer, (bool) ($data['notify'] ?? false), $data['note'] ?? null);
    }

    /**
     * Elle geçişin kuralları (kilitli sipariş üzerinde).
     */
    private function guardTransition(Order $order, OrderStatus $from, OrderStatus $to): void
    {
        // Kargoya verilmiş sipariş önce "Hazırlanıyor"a çekilerek de iptal edilemez (stok ve cari iki kez işlenirdi).
        $dispatchedBefore = $to === OrderStatus::Cancelled && ($from->isDispatched() || $order->shipped_at !== null);

        if ($dispatchedBefore || ! $from->canTransitionTo($to)) {
            throw new ShopException($dispatchedBefore
                ? __('Kargoya verilmiş / tamamlanmış sipariş iptal edilemez; ürünlerin geri dönüşü için iade talebi oluşturun.')
                : __(':from durumundaki sipariş :to yapılamaz.', ['from' => $from->label(), 'to' => $to->label()]));
        }
    }

    /**
     * Onay bekleyen vadeli siparişin onayı: limit / vade kararı hesap kilitliyken
     * yeniden alınır ("engelle" ise onaylanamaz); vade tarihini döndürür.
     */
    private function approveOnAccount(Order $order): CarbonImmutable
    {
        $account = Account::query()->with('dealerGroup')->lockForUpdate()->find($order->account_id);

        if ($account === null || ! CreditTerms::for($account)->isCredit()) {
            throw new ShopException(__('Müşterinin hesabı artık vadeli çalışmıyor; sipariş vadeli onaylanamaz.'));
        }

        $decision = app(CreditService::class)->decide($account, $this->ledger->orderAmount($order, $order->grand_total), $order, locking: true);

        if ($decision['action'] === LimitAction::Block) {
            throw new ShopException(__('Vadeli sipariş onaylanamıyor: :reason.', ['reason' => $decision['reason']]));
        }

        return CreditTerms::for($account)->dueDate();
    }

    /**
     * Fatura bilgisi (yalnız tamamlanan sipariş): no girilir / değiştirilir; null
     * kaldırır. Panelin Fatura kartı ve muhasebe eklentileri (kestikleri e-faturanın
     * numarasını yazar) bunu kullanır. Geçmişe not düşer, OrderInvoicedEvent yayılır.
     */
    public function recordInvoice(Order $order, ?string $number, ?User $causer = null): void
    {
        $number = $number === null || trim($number) === '' ? null : trim($number);

        if ($order->status !== OrderStatus::Completed) {
            throw new ShopException(__('Fatura bilgisi yalnızca tamamlanan siparişlere girilebilir.'));
        }

        $order->forceFill([
            'invoice_number' => $number,
            'invoiced_at' => $number === null ? null : ($order->invoiced_at ?? now()),
        ])->save();

        OrderHistory::query()->create([
            'order_id' => $order->id,
            'note' => $number === null ? __('Fatura bilgisi kaldırıldı.') : __('Fatura no :number ile faturalandırıldı.', ['number' => $number]),
            'user_id' => $causer?->id,
        ]);

        event(new OrderInvoicedEvent($order, $number, $causer));
    }

    /**
     * Yöneticinin ödeme durumu değişikliği. Geçişler: Ödendi (markPaid);
     * Ödendi / Kısmen → İade Edildi ya da Bekliyor (ödemeler ters kayıtla kapanır);
     * Bekliyor → Başarısız yalnız ödeme bekleyen siparişte (markPaymentFailed).
     */
    public function updatePaymentStatus(Order $order, PaymentStatus $status, User $causer): void
    {
        if ($status === PaymentStatus::Paid) {
            $this->markPaid($order, $causer, __('Ödeme yönetici tarafından onaylandı.'));

            return;
        }

        if ($status === PaymentStatus::Failed) {
            DB::transaction(function () use ($order) {
                $this->lockOrder($order);

                if ($order->payment_status !== PaymentStatus::Pending || $order->status !== OrderStatus::Pending) {
                    throw new ShopException(__('Yalnız ödemesi beklenen sipariş "Başarısız" yapılabilir.'));
                }
            });

            $this->markPaymentFailed($order, __('Yönetici ödemeyi başarısız işaretledi.'), $causer);

            return;
        }

        $previous = null;

        DB::transaction(function () use ($order, $status, $causer, &$previous) {
            // Ödeme bildirimi / sağlayıcı ile yarışmasın: güncel ödeme durumu kilit altında okunur.
            $this->lockOrder($order);
            $current = $order->payment_status;

            if ($current === $status) {
                return;
            }

            $previousStatus = $order->status;

            $settled = in_array($current, [PaymentStatus::Paid, PaymentStatus::Partial], true);

            if ($status === PaymentStatus::Refunded && ! $settled) {
                throw new ShopException(__('Ödemesi alınmamış sipariş "İade Edildi" yapılamaz.'));
            }

            // Sipariş "Başarısız" kalırken ödeme "Bekliyor" olursa iki alan çelişirdi.
            if ($status === PaymentStatus::Pending && $order->status === OrderStatus::Failed) {
                throw new ShopException(__('Başarısız siparişin ödemesi "Bekliyor" yapılamaz; "Ödendi" işaretleyin ya da siparişi iptal edin.'));
            }

            if ($status === PaymentStatus::Pending && ! in_array($current, [PaymentStatus::Paid, PaymentStatus::Partial, PaymentStatus::Failed], true)) {
                throw new ShopException(__('Ödeme durumu bu duruma geri alınamaz.'));
            }

            // Ödendi / Kısmen'den geri alınan ya da iade edilen siparişin ödemeleri ters kayıtla kapanır.
            if ($settled) {
                // Kısmi kart iadesi cariye ayrıca işlendi; tüm tahsilat ters çevrilirse fazla borç yazılırdı.
                $hasCardRefund = $order->payments()->where('status', PaymentStatus::Paid)
                    ->whereHas('refunds', fn ($q) => $q->where('status', '!=', RefundStatus::Failed->value))
                    ->exists();

                if ($hasCardRefund) {
                    throw new ShopException(__('Bu ödemede kart iadesi var; kalan tutarı Ödemeler kartından iade edin.'));
                }

                $order->payments()->where('status', PaymentStatus::Paid)->get()
                    ->each(function (Payment $p) use ($status, $causer): void {
                        $this->paymentRows->transition($p, $status === PaymentStatus::Refunded ? PaymentStatus::Refunded : PaymentStatus::Cancelled);
                        $this->ledger->reversePayment($p, $causer);
                    });
            }

            $order->refresh();
            $order->payment_status->assertTransition($status);
            $order->forceFill([
                'payment_status' => $status,
                'paid_at' => $status === PaymentStatus::Pending ? null : $order->paid_at,
            ])->save();

            $order->histories()->create([
                'status' => $order->status,
                'note' => __('Ödeme durumu: :status', ['status' => $status->label()]),
                'user_id' => $causer->id,
            ]);

            $previous = [$current, $previousStatus];
        });

        if ($previous !== null) {
            OrderPaymentStatusChangedEvent::dispatch($order->fresh(), $previous[0], $previous[1], $causer, null);
        }
    }

    /**
     * Yöneticinin sipariş içeriğini düzenleyemeyeceği durumun nedeni (null =
     * düzenlenebilir): yalnız bayi siparişi; kargoya verilmemiş, açık; ödemesi
     * hiç alınmamış ve sonuçlanmayı bekleyen ödemesi / havale bildirimi olmayan.
     */
    public function editBlocker(Order $order): ?string
    {
        $order->loadMissing('account');

        return match (true) {
            $order->account === null || ! $order->account->isDealer() => __('Yalnız bayi siparişleri düzenlenebilir.'),
            ! in_array($order->status, [OrderStatus::Pending, OrderStatus::AwaitingApproval, OrderStatus::Processing], true),
            $order->shipped_at !== null => __('Yalnız kargoya verilmemiş açık siparişler düzenlenebilir.'),
            $order->payment_status !== PaymentStatus::Pending => __('Ödemesi (kısmen) alınmış sipariş düzenlenemez.'),
            $order->payments()->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Paid])->exists() => __('Siparişin sonuçlanmamış bir ödemesi var; ödeme sonuçlanınca düzenleyin.'),
            PaymentNotification::query()->where('order_id', $order->id)->where('status', PaymentNotificationStatus::Pending)->exists() => __('Siparişin incelemede bekleyen havale bildirimi var.'),
            default => null,
        };
    }

    /**
     * Düzenleme ekranında bir ürünün satırları tek satır olarak gösterilir:
     * KDV hariç, indirim düşülmüş birim fiyat (satırlar net toplamı / adet).
     *
     * @param  Collection<int, OrderItem>  $items  aynı ürünün satırları
     */
    public static function editableUnitPrice(Collection $items): BigDecimal
    {
        $quantity = (int) $items->sum('quantity');
        $net = Money::add(...$items->map(fn (OrderItem $i) => Money::sub($i->line_total, $i->tax_amount))->all());

        return $quantity > 0 ? Money::div($net, $quantity, 4) : BigDecimal::zero();
    }

    /**
     * Yönetici sipariş içeriğini değiştirir (satır ekle / çıkar, adet, fiyat, kargo).
     * Değişmeyen ürünün satırları (kampanya indirimiyle) olduğu gibi kalır; değişen
     * ürün tek satıra indirilir. Kilit altında: stok geri alınıp yeni içerikle yeniden
     * düşülür (artan adette stok denetlenir), toplamlar ve ödeme farkı yeniden
     * hesaplanır, cari borç kesinleşmişse ters kayıt + yeni borçla eşitlenir.
     *
     * @param  list<array{product_id: string, quantity: int, unit_price: string, tax_rate: string}>  $lines  KDV hariç birim fiyat
     */
    public function updateItems(Order $order, array $lines, BigNumber|int|string $shipping, ?string $note, bool $notify, User $causer): void
    {
        if ($lines === []) {
            throw new ShopException(__('Siparişte en az bir ürün olmalı.'));
        }

        $previousTotal = null;

        DB::transaction(function () use ($order, $lines, $shipping, $note, $notify, $causer, &$previousTotal) {
            $this->lockOrder($order);

            if (($blocker = $this->editBlocker($order)) !== null) {
                throw new ShopException($blocker);
            }

            $previousTotal = $order->grand_total;
            $order->load('items.product');
            $groups = $order->items->groupBy('product_id');
            $products = Product::query()->withTrashed()->whereKey(array_column($lines, 'product_id'))->get()->keyBy('id');
            $keep = [];
            $fresh = [];

            foreach ($lines as $line) {
                $product = $products->get($line['product_id']);
                $group = $groups->get($line['product_id']);

                if ($product === null || ($group === null && ($product->trashed() || ! $product->isActive()))) {
                    throw new ShopException(__('Eklenen ürün bulunamadı ya da satışta değil.'));
                }

                $quantity = (int) $line['quantity'];
                $unit = Money::round($line['unit_price'], 4);
                $rate = Money::round($line['tax_rate']);

                // Değişmeyen ürün: satırları (kampanya indirimi, hediye) korunur.
                if ($group !== null
                    && (int) $group->sum('quantity') === $quantity
                    && self::editableUnitPrice($group)->isEqualTo($unit)
                    && $group->every(fn (OrderItem $i) => Money::decimal($i->tax_rate)->isEqualTo($rate))) {
                    array_push($keep, ...$group->pluck('id')->all());

                    continue;
                }

                $fresh[] = ['product' => $product, 'quantity' => $quantity, 'unit' => $unit, 'rate' => $rate];
            }

            $changed = $fresh !== [] || count($keep) !== $order->items->count()
                || ! Money::decimal($order->shipping_total)->isEqualTo(Money::round($shipping));

            if (! $changed) {
                throw new ShopException(__('Siparişte değişiklik yok.'));
            }

            $oldQuantities = $order->items->groupBy('product_id')->map(fn ($items) => (int) $items->sum('quantity'));
            $before = self::lineSummary($order->items);
            $restock = $order->stock_deducted;

            if ($restock) {
                // Stok eski içerikle geri alınır, yeni içerikle yeniden düşülür (satış sayısı nötr kalır).
                $this->stock->restoreForOrder($order, $causer);

                foreach ($order->items as $item) {
                    if ($item->product?->track_stock && $item->product->sales_count >= $item->quantity) {
                        $item->product->decrement('sales_count', $item->quantity);
                    }
                }
            }

            $order->items()->whereKeyNot($keep)->delete();

            foreach ($fresh as $line) {
                $row = Money::line($line['unit'], $line['quantity'], $line['rate']);

                $order->items()->create([
                    'product_id' => $line['product']->id,
                    'sku' => $line['product']->sku,
                    'name' => $line['product']->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit'],
                    'discount_amount' => 0,
                    'tax_rate' => $line['rate'],
                    'tax_amount' => $row['tax'],
                    'line_total' => $row['gross'],
                ]);
            }

            $order->unsetRelation('items');
            $items = $order->items()->get();

            // Artan adet stokla denetlenir (ön siparişe açık / stok takipsiz ürün hariç).
            $increased = $items->groupBy('product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'))
                ->filter(fn (int $quantity, string $productId) => $quantity > ($oldQuantities[$productId] ?? 0));

            if ($restock && $increased->isNotEmpty()) {
                $this->lockAndCheckStock($increased->map(fn (int $quantity, string $productId) => [
                    'product' => $products->get($productId),
                    'quantity' => $quantity,
                ])->values());
            }

            $subtotal = Money::add(...$items->map(fn (OrderItem $i) => Money::sub($i->line_total, $i->tax_amount))->all());
            $tax = Money::add(...$items->pluck('tax_amount')->all());
            $shippingTotal = Money::round($shipping);

            // Alıcı ödemeli siparişe kargo ücreti yazılırsa ücret toplama girer: sipariş artık
            // "alıcı ödemeli" gösterilmez, kargo siparişe eklenmiş olur (bayi kargoyu iki kez ödemesin).
            if ($shippingTotal->isPositive() && $order->shipping_payer === ShippingPayer::Receiver) {
                $order->shipping_payer = ShippingPayer::Buyer;
            }

            $order->forceFill([
                'subtotal' => $subtotal,
                'tax_total' => $tax,
                'discount_total' => Money::add(...$items->pluck('discount_amount')->all()),
                'shipping_total' => $shippingTotal,
                'payment_adjustment' => 0,
                'payment_adjustment_label' => null,
                'grand_total' => Money::add($subtotal, $tax, $shippingTotal),
            ])->save();

            $gateway = $this->payments->get($order->payment_method);

            if ($gateway !== null) {
                $currency = $this->currencies->find($order->currency_code) ?? $this->currencies->base();
                $this->applyPaymentAdjustment($order, $gateway, $order->user, $currency);
            }

            if ($restock) {
                $order->forceFill(['stock_deducted' => false]);
                $order->unsetRelation('items');
                $this->stock->deductForOrder($order);
            }

            $this->resyncOrderDebit($order, $causer);

            $order->histories()->create([
                'status' => $order->status,
                'note' => Str::limit(trim(__('Sipariş içeriği düzenlendi (toplam :old → :new).', [
                    'old' => Money::formatIn($previousTotal, $order->currency_code),
                    'new' => Money::formatIn($order->grand_total, $order->currency_code),
                ]).' '.($note ?? '')), 250),
                'notify_customer' => $notify,
                'user_id' => $causer->id,
            ]);

            // Satır satır fark; notun sınırına sığacak parçalara bölünür.
            $details = self::lineChanges($before, self::lineSummary($items), $order->currency_code);

            if ($order->quote_id !== null) {
                $details[] = __('Sipariş, bağlı olduğu :quote numaralı tekliften artık farklı.', [
                    'quote' => (string) $order->quote()->value('number'),
                ]);
            }

            foreach (self::chunkNotes($details, 250) as $chunk) {
                $order->histories()->create([
                    'status' => $order->status,
                    'note' => $chunk,
                    'notify_customer' => $notify,
                    'user_id' => $causer->id,
                ]);
            }
        });

        OrderUpdatedEvent::dispatch($order->fresh(), $causer, Money::decimal($previousTotal), $notify, $note);
    }

    /**
     * Ürün başına adet ve birim fiyat (KDV hariç, indirim dahil) özeti.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return array<string, array{name: string, quantity: int, unit: BigDecimal}>
     */
    private static function lineSummary(Collection $items): array
    {
        return $items->groupBy('product_id')->map(fn (Collection $group) => [
            'name' => (string) $group->first()->name,
            'quantity' => (int) $group->sum('quantity'),
            'unit' => self::editableUnitPrice($group),
        ])->all();
    }

    /**
     * Düzenleme öncesi / sonrası satır farkı, okunur cümleler olarak.
     *
     * @param  array<string, array{name: string, quantity: int, unit: BigDecimal}>  $before
     * @param  array<string, array{name: string, quantity: int, unit: BigDecimal}>  $after
     * @return list<string>
     */
    private static function lineChanges(array $before, array $after, ?string $currency): array
    {
        $changes = [];

        foreach ($after as $productId => $line) {
            $old = $before[$productId] ?? null;

            if ($old === null) {
                $changes[] = __('Eklendi: :name (:quantity × :price)', [
                    'name' => $line['name'], 'quantity' => $line['quantity'], 'price' => Money::formatIn($line['unit'], $currency),
                ]);
            } elseif ($old['quantity'] !== $line['quantity'] || ! $old['unit']->isEqualTo($line['unit'])) {
                $changes[] = __(':name: :old_quantity × :old_price → :quantity × :price', [
                    'name' => $line['name'],
                    'old_quantity' => $old['quantity'], 'old_price' => Money::formatIn($old['unit'], $currency),
                    'quantity' => $line['quantity'], 'price' => Money::formatIn($line['unit'], $currency),
                ]);
            }
        }

        foreach (array_diff_key($before, $after) as $line) {
            $changes[] = __('Çıkarıldı: :name (:quantity adet)', ['name' => $line['name'], 'quantity' => $line['quantity']]);
        }

        return $changes;
    }

    /**
     * Cümleleri "; " ile birleştirip her biri sınırı aşmayan notlara böler.
     *
     * @param  list<string>  $parts
     * @return list<string>
     */
    private static function chunkNotes(array $parts, int $limit): array
    {
        $chunks = [];
        $current = '';

        foreach ($parts as $part) {
            $part = Str::limit($part, $limit);
            $candidate = $current === '' ? $part : $current.'; '.$part;

            if (mb_strlen($candidate) > $limit && $current !== '') {
                $chunks[] = $current;
                $candidate = $part;
            }

            $current = $candidate;
        }

        return $current === '' ? $chunks : [...$chunks, $current];
    }

    /**
     * Düzenlenen siparişin kesinleşmiş cari borcu yeni tutarla yazılır: eski borç
     * ters kayıtla kapanır, yenisi aynı vadeyle açılır. Vadeli siparişte tutar
     * artıyorsa kredi kuralları yeniden uygulanır ("engelle" ise düzenleme durur).
     */
    private function resyncOrderDebit(Order $order, User $causer): void
    {
        $debit = $this->ledger->effectiveFor($order, TransactionType::Order);

        if ($debit === null) {
            return;
        }

        $amount = $this->ledger->orderAmount($order, $order->grand_total);

        if ($order->payment_method === OnAccountGateway::KEY && $amount->isGreaterThan(Money::decimal($debit->amount))) {
            $account = Account::query()->with('dealerGroup')->lockForUpdate()->findOrFail($order->account_id);
            $decision = app(CreditService::class)->decide($account, $amount, $order, locking: true);

            if ($decision['action'] === LimitAction::Block) {
                throw new ShopException(__('Sipariş bu tutarla kaydedilemiyor: :reason.', ['reason' => $decision['reason']]));
            }
        }

        $this->ledger->reverse($debit, $causer, __('Sipariş :number düzenlendi', ['number' => $order->number]));
        $this->ledger->recordOrder($order);
    }

    /**
     * Ödeme yöntemine özel fark (ör. havale indirimi): KDV dahil genel toplam
     * üzerinden oran; siparişe ayrı satır olarak yazılır ve genel toplama eklenir.
     */
    private function applyPaymentAdjustment(Order $order, PaymentGateway $gateway, ?User $user, Currency $currency): void
    {
        $context = PaymentContext::for($user, $order->grand_total, $currency);
        $rate = $gateway->adjustmentRate($context);

        if ($rate->isZero()) {
            return;
        }

        $adjustment = Money::percent($order->grand_total, $rate);

        $order->forceFill([
            'payment_adjustment' => $adjustment,
            'payment_adjustment_label' => $gateway->adjustmentLabel($context),
            'grand_total' => Money::add($order->grand_total, $adjustment),
        ])->save();
    }

    /**
     * Yöntemi bağlamda doğrular (sürücü + izinli yöntemler + en düşük tutar).
     */
    public function gatewayFor(?string $key, ?User $user, BigNumber|int|string $total, ?Currency $currency): PaymentGateway
    {
        $gateway = $this->payments->get($key);

        if ($gateway === null || ! array_key_exists($gateway->key(), $this->payments->available(PaymentContext::for($user, $total, $currency)))) {
            throw new ShopException(__('Seçilen ödeme yöntemi şu anda kullanılamıyor.'));
        }

        return $gateway;
    }

    /**
     * Günlük belge numarası (ör. S2611050001). Sayaç `document_sequences`
     * satırında kilitli artırılır; eşzamanlı iki istek aynı numarayı alamaz.
     * Sayacın kilidi çağıranın transaction'ı bitene kadar tutulur.
     */
    public static function nextNumber(string $prefix, string $table): string
    {
        $stamp = now()->format('ymd');
        $key = $table.':'.$prefix.$stamp;

        return DB::transaction(function () use ($prefix, $stamp, $table, $key): string {
            // Günün ilk numarası: sayaç, tabloda o gün için zaten verilmiş numaralardan başlar.
            DB::table('document_sequences')->insertOrIgnore([
                'key' => $key,
                'value' => DB::table($table)->where('number', 'like', $prefix.$stamp.'%')->count(),
            ]);

            $count = (int) DB::table('document_sequences')->where('key', $key)->lockForUpdate()->value('value');

            do {
                $count++;
                $number = $prefix.$stamp.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
            } while (DB::table($table)->where('number', $number)->exists());

            DB::table('document_sequences')->where('key', $key)->update(['value' => $count]);

            return $number;
        });
    }

    /**
     * Transaction içinde: siparişi kilitleyip güncel haliyle yeniden okur
     * (verilen modelin öznitelikleri de güncellenir). Siparişi kilitleyen her yol
     * (ödeme bildirimi onayı, ödeme bağlantısı …) bunu kullanır: kilit sırası tek.
     */
    public function lockOrder(Order $order): void
    {
        // Kilit sırası her yolda aynı: önce siparişin ödeme satırları, sonra sipariş.
        // Kart sürücüsü (HostedCardGateway::complete / fail) ve iade ödemeyi önce kilitler;
        // burada ters sıra (sipariş → ödeme) süre aşımıyla eşzamanlı bildirimde kilitlenmeye yol açardı.
        Payment::query()->withoutGlobalScopes()->where('order_id', $order->id)->orderBy('id')->lockForUpdate()->pluck('id');

        $locked = Order::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
        $order->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Siparişin öncelikli deposu: bayinin bölge deposu, yoksa varsayılan depo.
     * Stok önce buradan, yetmezse diğer satılabilir depolardan düşülür.
     */
    public static function warehouseFor(?string $accountId): ?string
    {
        $region = $accountId !== null
            ? Account::query()->with('warehouse')->find($accountId)?->regionWarehouse()
            : null;

        return $region?->id ?? Warehouse::default()?->id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function newOrder(array $data, ?User $user, Currency $currency, ?string $ip): Order
    {
        $billing = $data['billing'];
        $shipping = ($data['same_address'] ?? true) ? $billing : ($data['shipping'] ?? $billing);

        $order = new Order([
            'number' => self::nextNumber('S', 'orders'),
            'status' => OrderStatus::Pending,
            'payment_status' => PaymentStatus::Pending,
            'payment_method' => (string) $data['payment_method'],
            'user_id' => $user?->id,
            'account_id' => $user?->account_id,
            'warehouse_id' => self::warehouseFor($user?->account_id),
            'customer_name' => $billing['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'billing_address' => $billing,
            'shipping_address' => $shipping,
            'currency_code' => $currency->code,
            'exchange_rate' => $currency->exchange_rate,
            'base_exchange_rate' => Money::baseRate(),
            'customer_note' => $data['customer_note'] ?? null,
            'ip_address' => $ip,
            // Ödeme formundaki isteğe bağlı ticari elektronik ileti onayı.
            'marketing_consent_at' => filter_var($data['marketing_consent'] ?? false, FILTER_VALIDATE_BOOLEAN) ? now() : null,
        ]);

        $order->save();

        return $order;
    }

    /**
     * Sipariş kaydının ardından (aynı transaction): geçmiş, stok ayırma ve ödeme
     * sürücüsünün başlangıcı (yönlendirme isteyebilir; vadeli siparişin durumunu belirler).
     */
    private function afterPlaced(Order $order, PaymentGateway $gateway, ?string $extraNote = null, ?Payment $payment = null): void
    {
        $order->histories()->create([
            'status' => OrderStatus::Pending,
            'note' => __('Sipariş oluşturuldu (:method).', ['method' => PaymentMethods::label($order->payment_method)]),
        ]);

        if ($extraNote !== null) {
            $order->histories()->create(['status' => OrderStatus::Pending, 'note' => $extraNote]);
        }

        // Stok sipariş anında ayrılır (düşülür); iptalde ya da ödeme başarısız olursa geri eklenir.
        $this->stock->deductForOrder($order);

        if ($payment !== null) {
            // Ödeme kart ekranında sipariş açılmadan alındı: kayıt siparişe bağlanır.
            $payment->forceFill(['order_id' => $order->id, 'account_id' => $order->account_id, 'user_id' => $order->user_id])->save();

            return;
        }

        $order->paymentStart = $gateway->start($order);
    }

    /**
     * Sepetteki ürün satırlarını kilitleyip stoğu güncel değerle doğrular. Aynı
     * transaction içinde stok düşüldüğü için eşzamanlı siparişler son adedi
     * birlikte satamaz (ikinci sipariş kilidi bekler, sonra güncel stoğu görür).
     *
     * @param  Collection<int, array{product: Product, quantity: int}>  $lines
     */
    private function lockAndCheckStock(Collection $lines): void
    {
        $wanted = [];

        foreach ($lines as $line) {
            $id = $line['product']->id;
            $wanted[$id] = ($wanted[$id] ?? 0) + (int) $line['quantity'];
        }

        $products = Product::query()
            ->whereKey(array_keys($wanted))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($products as $product) {
            if (! $product->hasStockFor($wanted[$product->id])) {
                throw new ShopException(__(':name için yeterli stok yok (mevcut: :stock).', ['name' => $product->name, 'stock' => $product->stock]));
            }
        }
    }
}
