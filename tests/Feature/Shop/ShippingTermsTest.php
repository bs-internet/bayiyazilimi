<?php

declare(strict_types=1);

use App\Enums\Shop\CustomerType;
use App\Enums\Shop\SaleMode;
use App\Enums\Shop\ShippingPayer;
use App\Enums\Shop\StockMovementType;
use App\Enums\Status;
use App\Models\BankAccount;
use App\Models\Carrier;
use App\Models\Currency;
use App\Models\DealerGroup;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Shop\Basket;
use App\Services\Shop\OrderService;
use App\Services\Shop\ShippingService;
use App\Services\Shop\ShopSettings;
use App\Services\Shop\StockService;
use App\Support\Api\ApiAbilities;
use App\Support\Shop\ShippingTerms;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
    BankAccount::query()->create(['bank_name' => 'Test Bankası', 'account_holder' => 'Örnek A.Ş.', 'iban' => 'TR120006400000112345678901', 'status' => 'active']);

    $this->admin = User::factory()->admin()->create();
    $this->admin->assignRole('Super Admin');

    // Tek aktif firma: 0–10 desi 100 TL.
    Carrier::query()->update(['status' => Status::Passive->value, 'is_default' => false]);
    $this->carrier = Carrier::query()->where('code', 'YURTICI')->firstOrFail();
    $this->carrier->update(['status' => Status::Active->value, 'is_default' => true]);
    app(ShippingService::class)->saveRates($this->carrier, [['min_desi' => 0, 'max_desi' => 10, 'price' => 100]], $this->admin);

    $this->member = User::query()->where('email', 'user@user.com')->firstOrFail();
    $this->group = DealerGroup::query()->create(['name' => 'Kargo Grubu', 'discount_rate' => 0, 'payment_terms' => 'prepaid', 'payment_term_days' => 30, 'over_limit_action' => 'approval', 'overdue_action' => 'approval']);
    $this->account = $this->member->account;
    $this->account->update(['type' => CustomerType::Dealer, 'dealer_group_id' => $this->group->id, 'discount_rate' => 0]);

    $this->try = Currency::query()->where('code', 'TRY')->first();
    $this->product = Product::create([
        'sku' => 'KRG-1', 'name' => 'Kargo Ürünü', 'slug' => 'kargo-urunu', 'price' => 1000,
        'currency_id' => $this->try->id, 'tax_rate' => 20, 'sale_mode' => SaleMode::Cart, 'status' => Status::Active, 'desi' => 1,
    ]);
    app(StockService::class)->change($this->product, Warehouse::query()->where('code', 'DEPO')->first(), 100, StockMovementType::In);

    $this->place = function (): Order {
        $this->actingAs($this->member);
        $cart = Basket::cart();
        $cart->add($this->product->fresh(), 1);

        return app(OrderService::class)->placeFromCart($cart, [
            'email' => 'bayi@example.com', 'phone' => '05550000000',
            'billing' => ['type' => 'corporate', 'name' => 'Bayi', 'address' => 'Adres', 'city' => 'Bursa', 'district' => 'Nilüfer'],
            'same_address' => true, 'payment_method' => 'bank_transfer', 'carrier_id' => $this->carrier->id,
        ], $this->member->fresh(), $this->try);
    };
});

it('resolves the shipping rule from the dealer, then the dealer group, then the general setting', function () {
    ShopSettings::save(['shipping_payer' => 'buyer', 'free_shipping_threshold' => '5000']);

    expect(ShippingTerms::for($this->account->fresh())->payer)->toBe(ShippingPayer::Buyer)
        ->and(ShippingTerms::for($this->account->fresh())->threshold)->toEqualDecimal('5000');

    $this->group->update(['shipping_payer' => 'seller']);
    expect(ShippingTerms::for($this->account->fresh())->payer)->toBe(ShippingPayer::Seller);

    $this->account->update(['shipping_payer' => 'buyer', 'free_shipping_threshold' => '0']);
    $terms = ShippingTerms::for($this->account->fresh());
    expect($terms->payer)->toBe(ShippingPayer::Buyer)
        ->and($terms->threshold)->toEqualDecimal('0');

    // Bayi olmayan hesap ve ziyaretçi genel kuralı kullanır.
    expect(ShippingTerms::for(null)->payer)->toBe(ShippingPayer::Buyer);
});

it('charges shipping by default and records who pays on the order', function () {
    $order = ($this->place)();

    expect($order->shipping_total)->toBeMoney('100.00')
        ->and($order->shipping_payer)->toBe(ShippingPayer::Buyer);
});

it('adds no shipping for a cash-on-delivery dealer group and shows it on the order', function () {
    $this->group->update(['shipping_payer' => 'receiver']);

    $order = ($this->place)();

    expect($order->shipping_total)->toBeMoney('0.00')
        ->and($order->grand_total)->toBeMoney('1200.00')
        ->and($order->shipping_payer)->toBe(ShippingPayer::Receiver)
        ->and($order->shippingText(fn ($v) => (string) $v))->toBe('Alıcı ödemeli');

    $this->actingAs($this->admin)->get(route('panel.shop.orders.show', $order))
        ->assertInertia(fn (Assert $page) => $page->where('order.shipping_total_formatted', 'Alıcı ödemeli')->where('order.shipping_payer', 'receiver'));

    $token = $this->admin->createToken('kargo', [ApiAbilities::ORDERS_READ])->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson(route('api.v1.orders.show', $order->number))
        ->assertOk()->assertJsonPath('data.totals.shipping_payer', 'receiver');
});

it('gives free shipping to a dealer while others still pay, and uses the dealer threshold', function () {
    $this->account->update(['shipping_payer' => 'seller']);
    expect(($this->place)()->shipping_total)->toBeMoney('0.00');

    // Bayiye özel eşik: 1.200 TL'lik sepet 1.000 TL eşiği geçer.
    $this->account->update(['shipping_payer' => null, 'free_shipping_threshold' => '1000']);
    expect(($this->place)()->shipping_total)->toBeMoney('0.00');

    $this->account->update(['free_shipping_threshold' => null]);
    expect(($this->place)()->shipping_total)->toBeMoney('100.00');
});

it('uses a separate rule for storefront customers only when the storefront is on', function () {
    ShopSettings::save(['retail_shipping_payer' => 'receiver']);

    // Vitrin kurulu projede de mağaza kapalıyken başlanır.
    hooks()->filter('shop.storefront_enabled', fn () => false, PHP_INT_MAX);

    expect(ShippingTerms::for(null)->payer)->toBe(ShippingPayer::Buyer);

    hooks()->filter('shop.storefront_enabled', fn () => true, PHP_INT_MAX);

    expect(ShippingTerms::for(null)->payer)->toBe(ShippingPayer::Receiver)
        // Bayi vitrin kuralından etkilenmez.
        ->and(ShippingTerms::for($this->account->fresh())->payer)->toBe(ShippingPayer::Buyer);
});

it('saves the shipping rule on the settings screen, the dealer group and the dealer', function () {
    $this->actingAs($this->admin)->put(route('panel.shop.shipping-settings.update'), [
        'shipping_payer' => 'receiver', 'shipping_fee' => '0', 'free_shipping_threshold' => '0', 'default_product_desi' => '1',
        'retail_shipping_payer' => '', 'retail_free_shipping_threshold' => '',
    ])->assertSessionHasNoErrors();
    expect(ShopSettings::get('shipping_payer'))->toBe('receiver');

    $this->actingAs($this->admin)->put(route('panel.shop.dealer-groups.update', $this->group->id), [
        'name' => 'Kargo Grubu', 'discount_rate' => '0', 'payment_terms' => 'prepaid', 'payment_term_days' => '30',
        'over_limit_action' => 'approval', 'overdue_action' => 'approval',
        'shipping_payer' => 'buyer', 'free_shipping_threshold' => '2500,50',
    ])->assertSessionHasNoErrors();
    expect($this->group->fresh()->shipping_payer)->toBe('buyer')
        ->and($this->group->fresh()->free_shipping_threshold)->toEqualDecimal('2500.5');

    $this->actingAs($this->admin)->put(route('panel.shop.customers.type', $this->member->id), [
        'type' => 'dealer', 'dealer_group_id' => $this->group->id, 'shipping_payer' => 'seller', 'free_shipping_threshold' => '',
    ])->assertSessionHasNoErrors();
    expect($this->account->fresh()->shipping_payer)->toBe('seller')
        ->and($this->account->fresh()->free_shipping_threshold)->toBeNull();

    $this->actingAs($this->admin)->get(route('panel.shop.shipping.index'))
        ->assertInertia(fn (Assert $page) => $page->component('panel/shop/shipping/index')
            ->where('summaries', fn ($s) => isset($s['panel.shop.shipping-settings.edit'])
                && $s['panel.shop.shipping.dealers.index']['text'] === '1 bayide özel kural'));
});

it('reads and writes the dealer shipping rule over the api', function () {
    $token = $this->admin->createToken('kargo', [ApiAbilities::ACCOUNTS_READ, ApiAbilities::ACCOUNTS_WRITE])->plainTextToken;
    app('auth')->forgetGuards();

    $this->withToken($token)->patchJson(route('api.v1.accounts.update', $this->account->code), ['shipping_payer' => 'receiver'])
        ->assertOk()
        ->assertJsonPath('data.shipping.payer', 'receiver')
        ->assertJsonPath('data.shipping.account_payer', 'receiver');

    $this->withToken($token)->patchJson(route('api.v1.accounts.update', $this->account->code), ['shipping_payer' => 'nobody'])
        ->assertUnprocessable();

    $this->withToken($token)->getJson(route('api.v1.dealer-groups.index'))
        ->assertOk()->assertJsonPath('data.0.shipping_payer', null);
});

it('groups system tools under one menu and lists shipping as its own section', function () {
    $this->actingAs($this->admin)->get(route('panel.dashboard'))
        ->assertInertia(function (Assert $page) {
            $settings = collect($page->toArray()['props']['navigation'])->firstWhere('key', 'settings') ?? collect($page->toArray()['props']['navigation'])->last();
            $items = collect($settings['items']);
            $tools = $items->firstWhere('key', 'panel.tools');

            expect($tools)->not->toBeNull()
                ->and(collect($tools['items'])->pluck('key')->all())->toBe(['panel.tools.activity', 'panel.tools.cache', 'panel.settings.extensions', 'panel.settings.api-tokens'])
                ->and($items->pluck('key'))->not->toContain('panel.tools.activity')
                ->and(collect($items->firstWhere('key', 'panel.shop.shipping')['items'])->pluck('key')->all())->toContain('panel.shop.carriers.index');
        });
});

it('finds a product and marks it free shipping from the shipping section, then removes it', function () {
    $other = Product::create([
        'sku' => 'KRG-2', 'name' => 'Kargo Kutusu', 'slug' => 'kargo-kutusu', 'price' => 10,
        'currency_id' => $this->try->id, 'tax_rate' => 20, 'sale_mode' => SaleMode::Cart, 'status' => Status::Active, 'free_shipping' => true,
    ]);

    // Arama yalnız henüz ücretsiz kargolu olmayan ürünleri getirir.
    $this->actingAs($this->admin)->get(route('panel.shop.shipping.free-products.index', ['q' => 'Kargo']))
        ->assertInertia(fn (Assert $page) => $page->component('panel/shop/shipping/free-products')
            ->where('products.total', 1)
            ->where('products.data.0.id', $other->id)
            ->where('results', fn ($r) => collect($r)->pluck('id')->all() === [$this->product->id]));

    $this->actingAs($this->admin)->post(route('panel.shop.shipping.free-products.store'), ['product_id' => $this->product->id])
        ->assertSessionHasNoErrors();
    expect($this->product->fresh()->free_shipping)->toBeTrue()
        ->and(($this->place)()->shipping_total)->toBeMoney('0.00');

    $this->actingAs($this->admin)->delete(route('panel.shop.shipping.free-products.destroy', $this->product->id))
        ->assertSessionHasNoErrors();
    expect($this->product->fresh()->free_shipping)->toBeFalse();

    $this->actingAs($this->admin)->post(route('panel.shop.shipping.free-products.store'), ['product_id' => 'yok'])
        ->assertSessionHasErrors('product_id');
});

it('sets dealer group and dealer rules from the shipping section pages', function () {
    $this->actingAs($this->admin)->get(route('panel.shop.shipping.groups.index'))
        ->assertInertia(fn (Assert $page) => $page->component('panel/shop/shipping/groups')
            ->where('groups', fn ($g) => collect($g)->firstWhere('name', 'Kargo Grubu')['rule'] === null));

    $this->actingAs($this->admin)->put(route('panel.shop.shipping.groups.update', $this->group->id), ['shipping_payer' => 'seller'])
        ->assertSessionHasNoErrors();
    expect($this->group->fresh()->shipping_payer)->toBe('seller')
        ->and(($this->place)()->shipping_total)->toBeMoney('0.00');

    // Bayiyi arayıp bayiye özel kural: grubun ücretsiz kargosunun önüne geçer.
    $this->actingAs($this->admin)->get(route('panel.shop.shipping.dealers.index', ['q' => $this->account->code]))
        ->assertInertia(fn (Assert $page) => $page->component('panel/shop/shipping/dealers')
            ->where('dealers.total', 0)
            ->where('results.0.id', $this->account->id));

    $this->actingAs($this->admin)->put(route('panel.shop.shipping.dealers.update', $this->account->id), ['shipping_payer' => 'buyer', 'free_shipping_threshold' => ''])
        ->assertSessionHasNoErrors();
    expect(($this->place)()->shipping_total)->toBeMoney('100.00');

    $this->actingAs($this->admin)->get(route('panel.shop.shipping.dealers.index'))
        ->assertInertia(fn (Assert $page) => $page->where('dealers.total', 1)->where('dealers.data.0.rule', 'Alıcı Öder'));

    // Kuralı kaldır: gruptan gelir.
    $this->actingAs($this->admin)->put(route('panel.shop.shipping.dealers.update', $this->account->id), ['shipping_payer' => '', 'free_shipping_threshold' => ''])
        ->assertSessionHasNoErrors();
    expect($this->account->fresh()->shipping_payer)->toBeNull()
        ->and(($this->place)()->shipping_total)->toBeMoney('0.00');

    $this->actingAs($this->admin)->put(route('panel.shop.shipping.dealers.update', $this->account->id), ['shipping_payer' => 'nobody'])
        ->assertSessionHasErrors('shipping_payer');
});

it('lets the default carrier be unset or deactivated and falls back to the fixed fee', function () {
    ShopSettings::save(['shipping_fee' => '75']);

    // Varsayılan işareti kaldırılabilir; firma aktif kaldıkça ücret desi tablosundan gelir.
    $this->actingAs($this->admin)->post(route('panel.shop.carriers.update', $this->carrier->id), [
        'name' => $this->carrier->name, 'code' => $this->carrier->code, 'status' => 'active', 'is_default' => '0',
        'extra_desi_price' => '0', 'prices_include_tax' => '1',
    ])->assertSessionHasNoErrors();
    expect($this->carrier->fresh()->is_default)->toBeFalse()
        ->and(($this->place)()->shipping_total)->toBeMoney('100.00');

    // Varsayılan firma pasifleştirilebilir; işareti kalkar, aktif firma kalmayınca sabit ücret geçerlidir.
    $this->carrier->update(['is_default' => true]);
    $this->actingAs($this->admin)->patch(route('panel.shop.carriers.status', $this->carrier->id), ['status' => 'passive'])
        ->assertSessionHasNoErrors();
    expect($this->carrier->fresh())->status->toBe(Status::Passive)->is_default->toBeFalse()
        ->and(app(ShippingService::class)->defaultCarrier())->toBeNull()
        ->and(app(ShippingService::class)->quote(collect([['product' => $this->product, 'quantity' => 1]]), null, '1200', $this->try))->toBeMoney('75.00');

    $this->actingAs($this->admin)->get(route('panel.shop.shipping-settings.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('activeCarrier', null));
});
