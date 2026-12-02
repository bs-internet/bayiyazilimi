<?php

declare(strict_types=1);

use App\Enums\Shop\CustomerType;
use App\Enums\Shop\OrderStatus;
use App\Enums\Shop\PaymentStatus;
use App\Enums\Shop\SaleMode;
use App\Enums\Shop\ShippingPayer;
use App\Enums\Shop\StockMovementType;
use App\Enums\Shop\TransactionType;
use App\Enums\Status;
use App\Events\Shop\OrderPaymentStatusChangedEvent;
use App\Events\Shop\UnappliedPaymentReceivedEvent;
use App\Exceptions\Shop\ShopException;
use App\Models\AccountTransaction;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\Shop\OrderPaymentLinkNotification;
use App\Notifications\Shop\OrderUpdatedNotification;
use App\Notifications\Shop\UnpaidPaymentLinksNotification;
use App\Services\Shop\LedgerService;
use App\Services\Shop\OrderPaymentLinkService;
use App\Services\Shop\OrderService;
use App\Services\Shop\PaymentLinkReminderService;
use App\Services\Shop\ShopSettings;
use App\Services\Shop\StockService;
use App\Support\Api\ApiAbilities;
use App\Support\Payments\HostedCardGateway;
use App\Support\Payments\PaymentRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Yöneticinin bayi siparişini düzenlemesi, sipariş ekranından tahsilat ve
 * bayiye kartla ödeme bağlantısı (kart bilgisi panelde alınmaz).
 */
beforeEach(function () {
    $this->withoutVite();
    Notification::fake();

    $this->admin = User::factory()->admin()->create();
    $this->admin->assignRole('Super Admin');
    $this->member = User::query()->where('email', 'user@user.com')->firstOrFail();
    $this->account = $this->member->account;
    $this->account->update(['type' => CustomerType::Dealer]);
    $this->ledger = app(LedgerService::class);
    $this->warehouse = Warehouse::query()->where('code', 'DEPO')->firstOrFail();

    $try = Currency::query()->where('code', 'TRY')->firstOrFail();
    $this->product = fn (string $sku, int $stock, bool $backorder = false) => tap(Product::query()->create([
        'sku' => $sku, 'name' => "Ürün {$sku}", 'slug' => strtolower($sku), 'price' => 100,
        'currency_id' => $try->id, 'tax_rate' => 20, 'sale_mode' => SaleMode::Cart, 'status' => Status::Active,
        'track_stock' => true, 'allow_backorder' => $backorder,
    ]), fn (Product $p) => app(StockService::class)->change($p, $this->warehouse, $stock, StockMovementType::In));

    $this->a = ($this->product)('ED-A', 10);
    $this->b = ($this->product)('ED-B', 5);

    // Bayi siparişi: 2 × A (KDV dahil 120), havale; Hazırlanıyor → cari borcu yazılmış.
    $this->place = function (bool $confirm = true): Order {
        $order = app(OrderService::class)->placeExternal(
            [['product' => $this->a, 'quantity' => 2, 'unit_gross' => '120']],
            [
                'customer_name' => 'Bayi', 'email' => 'bayi@example.com', 'phone' => '0555',
                'billing' => ['name' => 'Bayi', 'address' => 'Adres', 'city' => 'Bursa'],
                'shipping' => ['name' => 'Bayi', 'address' => 'Adres', 'city' => 'Bursa'],
            ],
            $this->account,
            'bank_transfer',
        );
        $order->forceFill(['user_id' => $this->member->id])->save();

        if ($confirm) {
            app(OrderService::class)->changeStatus($order->fresh(), OrderStatus::Processing, [], $this->admin);
        }

        return $order->fresh();
    };

    $this->line = fn (Product $p, int $qty, string $unit) => ['product_id' => $p->id, 'quantity' => $qty, 'unit_price' => $unit, 'tax_rate' => '20'];
});

test('the admin edits a confirmed dealer order: stock, totals, ledger and history follow', function () {
    $order = ($this->place)();
    expect($this->ledger->balance($this->account->id))->toEqualDecimal('240.0');

    $this->actingAs($this->admin)
        ->get(route('panel.shop.orders.edit', $order->id))
        ->assertInertia(fn (Assert $page) => $page->component('panel/shop/orders/edit')
            ->where('order.items.0.quantity', 2)
            ->where('order.items.0.unit_price', '100.0000'));

    $this->actingAs($this->admin)
        ->put(route('panel.shop.orders.update', $order->id), [
            'items' => [($this->line)($this->a, 3, '90'), ($this->line)($this->b, 1, '50')],
            'shipping_total' => '0',
            'note' => 'Telefonda anlaşılan fiyat',
            'notify' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('panel.shop.orders.show', $order->id));

    $order->refresh();

    // 3 × 90 + 1 × 50 = 320 + %20 KDV = 384.
    expect($order->items()->count())->toBe(2)
        ->and($order->subtotal)->toBeMoney('320.00')
        ->and($order->grand_total)->toBeMoney('384.00')
        ->and($order->stock_deducted)->toBeTrue()
        ->and($this->a->fresh()->stock)->toBe(7)
        ->and($this->b->fresh()->stock)->toBe(4)
        ->and($this->ledger->balance($this->account->id))->toEqualDecimal('384.0')
        ->and(AccountTransaction::query()->where('source_id', $order->id)->where('type', TransactionType::Order)->whereNull('reversed_at')->whereNull('reversal_of')->sole()->amount)->toEqualDecimal('384.0')
        ->and($order->histories()->where('note', 'like', '%Telefonda%')->exists())->toBeTrue()
        ->and($order->histories()->where('note', 'like', '%Ürün ED-A: 2 × % → 3 × %')->exists())->toBeTrue()
        ->and($order->histories()->where('note', 'like', '%Eklendi: Ürün ED-B (1 × %')->exists())->toBeTrue();

    Notification::assertSentOnDemand(OrderUpdatedNotification::class);
});

test('editing keeps untouched lines and refuses stock shortages', function () {
    $order = ($this->place)();
    $itemId = $order->items()->sole()->id;

    // A aynı kalır (satırı korunur), B eklenir.
    app(OrderService::class)->updateItems($order, [($this->line)($this->a, 2, '100'), ($this->line)($this->b, 2, '40')], '0', null, false, $this->admin);
    expect($order->items()->where('id', $itemId)->exists())->toBeTrue();

    // Stoğu 5 olan B'den 6 istenemez; hiçbir şey değişmez.
    expect(fn () => app(OrderService::class)->updateItems($order->fresh(), [($this->line)($this->a, 2, '100'), ($this->line)($this->b, 6, '40')], '0', null, false, $this->admin))
        ->toThrow(ShopException::class);

    expect($order->fresh()->items()->where('product_id', $this->b->id)->sole()->quantity)->toBe(2)
        ->and($this->b->fresh()->stock)->toBe(3);

    Notification::assertSentOnDemandTimes(OrderUpdatedNotification::class, 0);
});

test('editing an order that came from a quote notes the difference and removed lines', function () {
    $order = ($this->place)();
    $quote = Quote::query()->forceCreate(['number' => 'TKL-ED1', 'customer_name' => 'Bayi', 'email' => 'bayi@example.test', 'account_id' => $this->account->id]);
    $order->forceFill(['quote_id' => $quote->id])->save();

    app(OrderService::class)->updateItems($order->fresh(), [($this->line)($this->b, 1, '40')], '0', null, false, $this->admin);

    expect($order->histories()->where('note', 'like', '%Çıkarıldı: Ürün ED-A (2 adet)%')->exists())->toBeTrue()
        ->and($order->histories()->where('note', 'like', '%TKL-ED1 numaralı tekliften artık farklı%')->exists())->toBeTrue()
        ->and($order->histories()->get()->every(fn ($h) => mb_strlen((string) $h->note) <= 250))->toBeTrue();
});

test('paid, shipped and storefront orders cannot be edited', function () {
    $paid = ($this->place)();
    app(OrderService::class)->updatePaymentStatus($paid, PaymentStatus::Paid, $this->admin);

    $this->actingAs($this->admin)
        ->put(route('panel.shop.orders.update', $paid->id), ['items' => [($this->line)($this->a, 1, '1')], 'shipping_total' => '0'])
        ->assertSessionHas('toast.type', 'warning');
    expect($paid->fresh()->grand_total)->toBeMoney('240.00');

    $this->actingAs($this->admin)->get(route('panel.shop.orders.edit', $paid->id))
        ->assertRedirect(route('panel.shop.orders.show', $paid->id));

    $storefront = ($this->place)();
    $this->account->update(['type' => CustomerType::Customer]);
    expect(app(OrderService::class)->editBlocker($storefront->fresh()))->not->toBeNull();
});

test('a collection entered from the order screen confirms a waiting order and closes it', function () {
    $order = ($this->place)(confirm: false);
    expect($order->status)->toBe(OrderStatus::Pending);

    $this->actingAs($this->admin)
        ->post(route('panel.shop.ledger.collect', $this->account->id), [
            'type' => 'cash', 'amount' => '240', 'order_ids' => [$order->id],
        ])
        ->assertSessionHasNoErrors();

    $order->refresh();
    expect($order->status)->toBe(OrderStatus::Processing)
        ->and($order->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->ledger->balance($this->account->id))->toEqualDecimal('0.0');
});

test('the admin sends a card payment link and the dealer pays the order on the provider page', function () {
    $gateway = Mockery::mock(HostedCardGateway::class)->makePartial();
    $gateway->shouldReceive('key')->andReturn('test_card');
    $gateway->shouldReceive('label')->andReturn('Test Kart');
    $gateway->shouldReceive('available')->andReturn(true);
    app(PaymentRegistry::class)->add($gateway);

    $order = ($this->place)();

    $this->actingAs($this->admin)->get(route('panel.shop.orders.show', $order->id))
        ->assertInertia(fn (Assert $page) => $page->where('manage.card_link', true)->where('manage.payable', '240.00'));

    $this->actingAs($this->admin)
        ->post(route('panel.shop.orders.payment-link', $order->id))
        ->assertSessionHas('toast.type', 'success');
    Notification::assertSentOnDemand(OrderPaymentLinkNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'bayi@example.com');

    $this->flushSession();
    $this->actingAs($this->member)->get(route('app.shop.orders.show', ['order' => $order->id, 'ode' => 1]))
        ->assertInertia(fn (Assert $page) => $page->where('cardPayment.open', true)->has('cardPayment.gateways', 1));

    $this->actingAs($this->member)
        ->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'test_card'])
        ->assertRedirectContains('/odeme/kart/');

    $payment = Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->sole();
    expect($payment->amount)->toBeMoney('240.00')->and($payment->method)->toBe('test_card');

    // Başarısız deneme siparişe dokunmaz (siparişin yöntemi havale).
    (fn () => $this->fail($payment, 'red'))->call($gateway);
    expect($order->fresh()->status)->toBe(OrderStatus::Processing)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Failed);

    $this->actingAs($this->member)->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'test_card']);
    $retry = Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->sole();
    (fn () => $this->complete($retry, '240.00', 1, []))->call($gateway);

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($this->ledger->balance($this->account->id))->toEqualDecimal('0.0');

    // Ödenmiş sipariş için bağlantı yok.
    $this->flushSession();
    $this->actingAs($this->admin)
        ->post(route('panel.shop.orders.payment-link', $order->id))
        ->assertSessionHas('toast.type', 'warning');
});

test('an unpaid payment link is reminded to admins each morning until it is paid', function () {
    $gateway = Mockery::mock(HostedCardGateway::class)->makePartial();
    $gateway->shouldReceive('key')->andReturn('test_card');
    $gateway->shouldReceive('label')->andReturn('Test Kart');
    $gateway->shouldReceive('available')->andReturn(true);
    app(PaymentRegistry::class)->add($gateway);

    $order = ($this->place)();
    app(OrderPaymentLinkService::class)->send($order, $this->admin);
    $reminders = app(PaymentLinkReminderService::class);

    // Gönderildiği gün hatırlatılmaz; süre dolunca özet gider.
    expect($reminders->run())->toBe(0)
        ->and($reminders->run(CarbonImmutable::now()->addDays(3)->addMinute()))->toBe(1);
    Notification::assertSentTo($this->admin, UnpaidPaymentLinksNotification::class, fn ($n) => $n->rows[0]['number'] === $order->number && $n->rows[0]['amount'] !== '');

    // Ayar 0 ise kapalı; ödenen sipariş listeden düşer.
    ShopSettings::save(['payment_link_reminder_days' => '0']);
    expect($reminders->run(CarbonImmutable::now()->addDays(3)->addMinute()))->toBe(0);

    ShopSettings::save(['payment_link_reminder_days' => '3']);
    $this->actingAs($this->member)->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'test_card']);
    $payment = Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->sole();
    (fn () => $this->complete($payment, '240.00', 1, []))->call($gateway);

    expect($reminders->run(CarbonImmutable::now()->addDays(3)->addMinute()))->toBe(0);
});

test('a shipping fee written on a cash-on-delivery order makes the order buyer-paid, so shipping is not paid twice', function () {
    $order = ($this->place)();
    $order->forceFill(['shipping_payer' => ShippingPayer::Receiver])->save();

    // Kargo ücretsiz düzenleme alıcı ödemeli kalır.
    app(OrderService::class)->updateItems($order->fresh(), [($this->line)($this->a, 3, '100')], '0', null, false, $this->admin);
    expect($order->fresh()->shipping_payer)->toBe(ShippingPayer::Receiver);

    // Ücret yazılınca toplama girer; sipariş artık "alıcı ödemeli" görünmez.
    app(OrderService::class)->updateItems($order->fresh(), [($this->line)($this->a, 2, '100')], '50', null, false, $this->admin);
    expect($order->fresh()->shipping_payer)->toBe(ShippingPayer::Buyer)
        ->and($order->fresh()->grand_total)->toBeMoney('290.00')
        ->and($order->fresh()->shipping_total)->toBeMoney('50.00')
        ->and($order->fresh()->shippingText(fn ($v) => (string) $v))->not->toBe('Alıcı ödemeli');
});

test('a dealer opening the card page twice gets one pending payment, never two', function () {
    $card = fn (string $key) => tap(Mockery::mock(HostedCardGateway::class)->makePartial(), function ($g) use ($key) {
        $g->shouldReceive('key')->andReturn($key);
        $g->shouldReceive('label')->andReturn($key);
        $g->shouldReceive('available')->andReturn(true);
        app(PaymentRegistry::class)->add($g);
    });
    Event::fake([UnappliedPaymentReceivedEvent::class]);
    $first = $card('kart_a');
    $second = $card('kart_b');
    $order = ($this->place)();

    $this->actingAs($this->member)->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'kart_a']);
    $this->actingAs($this->member)->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'kart_a']);
    expect(Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->count())->toBe(1);

    // Başka sürücüye geçince önceki deneme başarısız sayılır (iptal değil).
    $this->actingAs($this->member)->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'kart_b']);
    $pending = Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->sole();
    $replaced = Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Failed)->sole();
    expect($pending->method)->toBe('kart_b')->and($replaced->method)->toBe('kart_a');

    // Bayi eski denemeyi diğer sekmede sağlayıcıda tamamlarsa kart çekilmiştir: ödeme siparişe uygulanır.
    (fn () => $this->complete($replaced, '240.00', 1, []))->call($first);
    expect($replaced->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);

    // Yeni deneme de tamamlanırsa para kaybolmaz: sipariş zaten ödendiği için cariye alacak yazılır.
    (fn () => $this->complete($pending, '240.00', 1, []))->call($second);
    expect($pending->fresh()->status)->toBe(PaymentStatus::Paid);
    Event::assertDispatched(UnappliedPaymentReceivedEvent::class, fn ($e) => $e->payment->is($pending));
});

test('a short card payment is not applied to the order but credited to the ledger', function () {
    Event::fake([UnappliedPaymentReceivedEvent::class]);
    $gateway = Mockery::mock(HostedCardGateway::class)->makePartial();
    $gateway->shouldReceive('key')->andReturn('test_card');
    $gateway->shouldReceive('label')->andReturn('Test Kart');
    $gateway->shouldReceive('available')->andReturn(true);
    app(PaymentRegistry::class)->add($gateway);

    $order = ($this->place)();
    $this->actingAs($this->member)->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'test_card']);
    $payment = Payment::query()->where('order_id', $order->id)->where('status', PaymentStatus::Pending)->sole();

    (fn () => $this->complete($payment, '100.00', 1, []))->call($gateway);

    // Alınan tutar cariye işlenir ve siparişin borcuna dağılır (kısmen ödendi); sipariş ödendi sayılmaz.
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Partial)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->amount)->toBeMoney('100.00')
        ->and($this->ledger->balance($this->account->id))->toEqualDecimal('140.0');
    Event::assertDispatched(UnappliedPaymentReceivedEvent::class, fn ($e) => $e->order?->is($order));
});

test('a failed or reverted order payment is announced with an event', function () {
    Event::fake([OrderPaymentStatusChangedEvent::class]);

    $waiting = ($this->place)(confirm: false);
    app(OrderService::class)->updatePaymentStatus($waiting, PaymentStatus::Failed, $this->admin);
    Event::assertDispatched(OrderPaymentStatusChangedEvent::class, fn ($e) => $e->order->is($waiting)
        && $e->previous === PaymentStatus::Pending && $e->previousStatus === OrderStatus::Pending
        && $e->order->status === OrderStatus::Failed && $e->causer?->is($this->admin));

    $paid = ($this->place)();
    app(OrderService::class)->updatePaymentStatus($paid, PaymentStatus::Paid, $this->admin);
    app(OrderService::class)->updatePaymentStatus($paid->fresh(), PaymentStatus::Pending, $this->admin);
    Event::assertDispatched(OrderPaymentStatusChangedEvent::class, fn ($e) => $e->order->is($paid) && $e->previous === PaymentStatus::Paid);
});

test('another dealer cannot pay someone else\'s order', function () {
    $order = ($this->place)();
    $other = User::factory()->member()->create();

    $this->actingAs($other)
        ->post(route('app.shop.orders.pay', $order->id), ['gateway' => 'test_card'])
        ->assertNotFound();
});

test('the api edits an order, enters a collection for it and sends the payment link like the panel', function () {
    $order = ($this->place)(confirm: false);
    $token = $this->admin->createToken('test', [ApiAbilities::ORDERS_WRITE, ApiAbilities::LEDGER_WRITE])->plainTextToken;
    $api = function () use ($token) {
        app('auth')->forgetGuards();

        return $this->withToken($token);
    };

    // A'nın fiyatı korunur (100 + KDV), B'ye bayi fiyatı (100) uygulanır; kargo 10.
    $api()->putJson(route('api.v1.orders.lines', $order->number), [
        'lines' => [['sku' => 'ED-A', 'quantity' => 1], ['sku' => 'ED-B', 'quantity' => 1, 'unit_price' => '50']],
        'shipping_total' => '10',
        'note' => 'ERP düzeltmesi',
    ])->assertOk()
        ->assertJsonPath('data.totals.subtotal', '150.00')
        ->assertJsonCount(2, 'data.lines');

    expect($this->a->fresh()->stock)->toBe(9)->and($this->b->fresh()->stock)->toBe(4);

    $api()->putJson(route('api.v1.orders.lines', $order->number), ['lines' => [['sku' => 'YOK', 'quantity' => 1]]])
        ->assertUnprocessable();

    // Tutarsız tahsilat: siparişin açık tutarı alınır, bekleyen sipariş onaylanır.
    $api()->postJson(route('api.v1.orders.collections', $order->number), ['type' => 'bank_transfer'])
        ->assertOk()
        ->assertJsonPath('data.status', OrderStatus::Processing->value)
        ->assertJsonPath('data.payment.status', PaymentStatus::Paid->value);

    $api()->postJson(route('api.v1.orders.collections', $order->number), ['type' => 'cheque', 'amount' => '1'])
        ->assertUnprocessable();

    // Ödenmiş sipariş: düzenlenemez, bağlantı gönderilemez.
    $api()->putJson(route('api.v1.orders.lines', $order->number), ['lines' => [['sku' => 'ED-A', 'quantity' => 2]]])
        ->assertUnprocessable();
    $api()->postJson(route('api.v1.orders.payment-link', $order->number))->assertUnprocessable();
});

test('a retried mcp collection with the same idempotency key is recorded once', function () {
    $order = ($this->place)();
    $token = $this->admin->createToken('test', [ApiAbilities::LEDGER_WRITE, ApiAbilities::ORDERS_READ])->plainTextToken;
    $rpc = function (array $message) use ($token) {
        app('auth')->forgetGuards();

        return $this->withToken($token)->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, ...$message])->assertOk();
    };
    $collect = fn (array $arguments) => $rpc(['method' => 'tools/call', 'params' => ['name' => 'collect_order_payment', 'arguments' => $arguments]])->json('result');

    $tool = collect($rpc(['method' => 'tools/list'])->json('result.tools'))->firstWhere('name', 'collect_order_payment');
    expect($tool['inputSchema']['required'])->toContain('idempotency_key')
        ->and($tool['inputSchema']['properties'])->toHaveKey('idempotency_key');

    // Anahtarsız çağrı API'ye gitmez.
    expect($collect(['number' => $order->number, 'type' => 'cash', 'amount' => '100'])['isError'])->toBeTrue()
        ->and($this->ledger->balance($this->account->id))->toEqualDecimal('240.0');

    // Zaman aşımından sonra aynı anahtarla yeniden deneme: tahsilat bir kez yazılır.
    $arguments = ['number' => $order->number, 'type' => 'cash', 'amount' => '100', 'idempotency_key' => 'tahsilat-1'];
    expect($collect($arguments)['isError'])->toBeFalse();
    expect($collect($arguments)['isError'])->toBeFalse();
    expect($this->ledger->balance($this->account->id))->toEqualDecimal('140.0');

    // Aynı anahtar başka bir tutarla reddedilir; yeni anahtar yeni tahsilattır.
    expect($collect([...$arguments, 'amount' => '50'])['isError'])->toBeTrue();
    expect($collect([...$arguments, 'idempotency_key' => 'tahsilat-2'])['isError'])->toBeFalse();
    expect($this->ledger->balance($this->account->id))->toEqualDecimal('40.0');
});

test('the api payment link mails the dealer and needs the panel permission too', function () {
    $gateway = Mockery::mock(HostedCardGateway::class)->makePartial();
    $gateway->shouldReceive('key')->andReturn('test_card');
    $gateway->shouldReceive('label')->andReturn('Test Kart');
    $gateway->shouldReceive('available')->andReturn(true);
    app(PaymentRegistry::class)->add($gateway);

    $order = ($this->place)();

    app('auth')->forgetGuards();
    $this->withToken($this->admin->createToken('test', [ApiAbilities::ORDERS_WRITE])->plainTextToken)
        ->postJson(route('api.v1.orders.payment-link', $order->number))
        ->assertOk()
        ->assertJsonPath('amount', '240.00');
    Notification::assertSentOnDemand(OrderPaymentLinkNotification::class);

    // Durum yetkisi olan ama düzenleme / bağlantı yetkisi olmayan yönetici.
    $role = Role::query()->create(['name' => 'Sipariş durumu', 'guard_name' => 'web']);
    $role->givePermissionTo('panel.shop.orders.status');
    $limited = User::factory()->admin()->create();
    $limited->syncRoles([$role]);
    $token = $limited->createToken('test', [ApiAbilities::ORDERS_WRITE])->plainTextToken;

    app('auth')->forgetGuards();
    $this->withToken($token)->postJson(route('api.v1.orders.payment-link', $order->number))->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($token)->putJson(route('api.v1.orders.lines', $order->number), ['lines' => [['sku' => 'ED-A', 'quantity' => 1]]])
        ->assertForbidden();
    expect($order->fresh()->grand_total)->toBeMoney('240.00');
});
