<?php

declare(strict_types=1);

use App\Enums\Shop\CustomerType;
use App\Enums\Shop\SaleMode;
use App\Enums\Shop\StockMovementType;
use App\Enums\Status;
use App\Enums\UserStatus;
use App\Models\Account;
use App\Models\Currency;
use App\Models\Product;
use App\Models\SavedCart;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Shop\ShopSettings;
use App\Services\Shop\StockService;
use App\Support\Api\ApiAbilities;
use App\Support\Api\DealerApiAbilities;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

function dealerToken(User $user, array $abilities = [DealerApiAbilities::READ, DealerApiAbilities::CART]): string
{
    app('auth')->forgetGuards();

    return $user->createToken('asistan', $abilities)->plainTextToken;
}

function dealerApi(string $token): mixed
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->withHeader('Accept', 'application/json');
}

function dealerTool(string $token, string $name, array $arguments = []): array
{
    return dealerApi($token)->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]])
        ->assertOk()->json('result');
}

beforeEach(function () {
    $this->withoutVite();
    Notification::fake();
    ShopSettings::save(['dealer_api_enabled' => true]);

    $this->account = Account::query()->create(['code' => 'EGE1', 'title' => 'Ege Hırdavat', 'type' => CustomerType::Dealer]);
    $this->account->forceFill(['discount_rate' => 10])->save();
    $this->dealer = User::factory()->member()->create(['account_id' => $this->account->id]);

    $warehouse = Warehouse::query()->where('code', 'DEPO')->firstOrFail();
    $this->product = Product::query()->create([
        'sku' => 'B-120', 'name' => 'Basınç hortumu', 'slug' => 'basinc-hortumu', 'price' => 100,
        'currency_id' => Currency::query()->where('code', 'TRY')->value('id'), 'tax_rate' => 20,
        'sale_mode' => SaleMode::Cart, 'status' => Status::Active,
    ]);
    app(StockService::class)->change($this->product, $warehouse, 30, StockMovementType::In);
});

test('the dealer api is closed unless enabled and only for the dealer\'s own token', function () {
    $token = dealerToken($this->dealer);
    dealerApi($token)->getJson(route('api.v1.me.summary'))->assertOk()->assertJsonPath('data.code', 'EGE1');

    ShopSettings::save(['dealer_api_enabled' => false]);
    dealerApi($token)->getJson(route('api.v1.me.summary'))->assertForbidden();
    ShopSettings::save(['dealer_api_enabled' => true]);

    // Bayi anahtarı yönetici API'sine giremez; yöneticinin anahtarı bayi API'sine giremez.
    dealerApi($token)->getJson(route('api.v1.products.index'))->assertUnauthorized();
    $admin = User::factory()->admin()->create();
    dealerApi(dealerToken($admin, [ApiAbilities::PRODUCTS_READ]))->getJson(route('api.v1.me.summary'))->assertUnauthorized();

    $this->dealer->update(['status' => UserStatus::Passive]);
    dealerApi($token)->getJson(route('api.v1.me.summary'))->assertUnauthorized();
});

test('products come with the dealer price and orders only from the dealer\'s account', function () {
    $token = dealerToken($this->dealer);

    // 100 − %10 bayi iskontosu = 90; KDV dahil 108.
    dealerApi($token)->getJson(route('api.v1.me.products', ['q' => 'B-120']))->assertOk()
        ->assertJsonPath('data.0.sku', 'B-120')
        ->assertJsonPath('data.0.price', '90.00')
        ->assertJsonPath('data.0.price_with_tax', '108.00')
        ->assertJsonPath('data.0.stock', 30);

    $other = Account::query()->create(['code' => 'BASKA', 'title' => 'Başka Bayi', 'type' => CustomerType::Dealer]);
    $foreign = User::factory()->member()->create(['account_id' => $other->id]);
    dealerApi(dealerToken($foreign))->getJson(route('api.v1.me.summary'))->assertJsonPath('data.code', 'BASKA');

    dealerApi($token)->getJson(route('api.v1.me.orders.index'))->assertOk()->assertJsonCount(0, 'data');
    dealerApi($token)->getJson(route('api.v1.me.transactions'))->assertOk()->assertJsonPath('data.currency', 'TRY');
});

test('the assistant prepares a saved cart but never places an order', function () {
    $token = dealerToken($this->dealer);

    $result = dealerApi($token)->postJson(route('api.v1.me.carts.store'), [
        'name' => 'Haftalık',
        'lines' => [['sku' => 'B-120', 'quantity' => 4], ['sku' => 'YOK-1', 'quantity' => 1], ['sku' => 'B-120', 'quantity' => 999]],
    ])->assertCreated();

    expect($result->json('data.added'))->toHaveCount(1)
        ->and($result->json('data.failed'))->toHaveCount(2);

    $cart = SavedCart::query()->sole();
    expect($cart->account_id)->toBe($this->account->id)
        ->and($cart->quantities())->toBe([$this->product->id => 4]);
    $this->assertDatabaseCount('orders', 0);

    dealerApi(dealerToken($this->dealer, [DealerApiAbilities::READ]))->postJson(route('api.v1.me.carts.store'), ['lines' => [['sku' => 'B-120', 'quantity' => 1]]])->assertForbidden();

    $this->dealer->update(['status' => UserStatus::Draft]);
    dealerApi($token)->postJson(route('api.v1.me.carts.store'), ['lines' => [['sku' => 'B-120', 'quantity' => 1]]])->assertForbidden();
});

test('the dealer mcp lists only dealer tools and runs them through the dealer api', function () {
    $token = dealerToken($this->dealer);

    $tools = collect(dealerApi($token)->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name');
    expect($tools)->toContain('get_my_account', 'search_products', 'prepare_cart')
        ->not->toContain('create_order', 'list_accounts', 'set_stock');

    expect(dealerTool($token, 'search_products', ['q' => 'hortum'])['structuredContent']['data'][0]['price'])->toBe('90.00');
    expect(dealerTool($token, 'get_my_account')['structuredContent']['data']['title'])->toBe('Ege Hırdavat');
    expect(dealerTool($token, 'prepare_cart', ['lines' => [['sku' => 'B-120', 'quantity' => 2]]])['isError'])->toBeFalse();

    $readOnly = dealerToken($this->dealer, [DealerApiAbilities::READ]);
    $names = collect(dealerApi($readOnly)->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->json('result.tools'))->pluck('name');
    expect($names)->not->toContain('prepare_cart');
});

test('dealers open and revoke their own assistant keys; admins switch the feature', function () {
    $this->actingAs($this->dealer)->get(route('app.account.assistant.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('app/account/assistant')->has('abilities', 2));

    $this->actingAs($this->dealer)->post(route('app.account.assistant.store'), ['name' => 'Claude', 'abilities' => [DealerApiAbilities::READ]])
        ->assertRedirect(route('app.account.assistant.index'));
    $this->actingAs($this->dealer)->post(route('app.account.assistant.store'), ['name' => 'Yetkisiz', 'abilities' => ['products:write']])->assertSessionHasErrors('abilities.0');
    $token = $this->dealer->tokens()->sole();
    expect($token->abilities)->toBe([DealerApiAbilities::READ])
        ->and($token->expires_at)->not->toBeNull();

    $other = User::factory()->member()->create(['account_id' => $this->account->id]);
    $this->actingAs($other)->delete(route('app.account.assistant.destroy', $token->id))->assertNotFound();
    $this->actingAs($this->dealer)->delete(route('app.account.assistant.destroy', $token->id))->assertRedirect();
    expect($this->dealer->tokens()->count())->toBe(0);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->put(route('panel.settings.api-tokens.dealer-access'), ['enabled' => false])->assertRedirect();
    expect(ShopSettings::bool('dealer_api_enabled'))->toBeFalse();
    $this->actingAs($this->dealer)->get(route('app.account.assistant.index'))->assertNotFound();
});
