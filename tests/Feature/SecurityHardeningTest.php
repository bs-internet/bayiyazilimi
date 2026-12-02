<?php

declare(strict_types=1);

use App\Enums\Shop\CustomerType;
use App\Models\Account;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Panel\Settings\ApiTokens\ApiTokenService;
use App\Services\Shop\ShopSettings;
use App\Support\Api\ApiAbilities;
use App\Support\Api\DealerApiAbilities;
use App\Support\Security\PublicUrl;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Webhooks\WebhookService;
use Illuminate\Support\Facades\Http;

/**
 * Yayın öncesi denetimin güvenlik maddeleri: dış adres denetimi (SSRF), webhook
 * gönderiminin kapalı adreste sonuçlanması, MCP toplu istek sınırı, hesap güvenliği
 * uçlarının hız sınırı ve bayi asistan anahtarı sayısı.
 */
test('outgoing addresses must resolve and every address must be public', function () {
    PublicUrl::fake([
        'acik.test' => '93.184.216.34',
        'karisik.test' => ['93.184.216.34', '::1'],
        'ic.test' => '10.0.0.5',
        'ipv6.test' => '2606:2800:220:1::1',
    ]);

    expect(PublicUrl::resolve('https://acik.test/a'))->toBe('93.184.216.34')
        ->and(PublicUrl::resolve('https://karisik.test/a'))->toBeNull()
        ->and(PublicUrl::resolve('https://ic.test/a'))->toBeNull()
        ->and(PublicUrl::resolve('https://cozulmeyen.test/a'))->toBeNull()
        ->and(PublicUrl::resolve('http://169.254.169.254/latest'))->toBeNull()
        ->and(PublicUrl::resolve('https://ipv6.test/a'))->toBe('2606:2800:220:1::1');

    // Bağlantı denetlenen IP'ye sabitlenir.
    expect(PublicUrl::pinnedOptions('https://acik.test:8443/a')['curl'][CURLOPT_RESOLVE])->toBe(['acik.test:8443:93.184.216.34'])
        ->and(PublicUrl::pinnedOptions('http://ipv6.test/a')['curl'][CURLOPT_RESOLVE])->toBe(['ipv6.test:80:[2606:2800:220:1::1]'])
        ->and(PublicUrl::pinnedOptions('https://ic.test/a'))->toBeNull();
});

test('a delivery to a webhook that was switched off is closed instead of waiting forever', function () {
    Http::fake();
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.test/x', 'secret' => 'whsec_x', 'events' => ['*'], 'active' => false]);

    app(WebhookService::class)->queue($endpoint, WebhookEvents::PING, []);

    expect(WebhookDelivery::query()->sole()->status)->toBe(WebhookDelivery::FAILED);
    Http::assertNothingSent();
});

test('a webhook is switched off after repeated failures', function () {
    Http::fake(['hooks.test/*' => Http::response('hata', 500)]);
    $endpoint = WebhookEndpoint::query()->create(['url' => 'https://hooks.test/x', 'secret' => 'whsec_x', 'events' => ['*'], 'active' => true]);
    $endpoint->forceFill(['failure_count' => WebhookEndpoint::DISABLE_AFTER_FAILURES - 1])->save();

    app(WebhookService::class)->queue($endpoint, WebhookEvents::PING, []);

    expect($endpoint->fresh()->failure_count)->toBe(WebhookEndpoint::DISABLE_AFTER_FAILURES)
        ->and($endpoint->fresh()->active)->toBeFalse();
});

test('the mcp server refuses an oversized batch', function () {
    $admin = User::query()->where('email', 'admin@admin.com')->firstOrFail();
    $token = $admin->createToken('mcp', [ApiAbilities::PRODUCTS_READ])->plainTextToken;
    $batch = array_map(fn (int $i) => ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'ping'], range(1, 21));

    $this->withToken($token)->postJson(route('mcp'), $batch)->assertStatus(400)->assertJsonPath('error.code', -32600);

    app('auth')->forgetGuards();
    $this->withToken($token)->postJson(route('mcp'), array_slice($batch, 0, 20))->assertOk()->assertJsonCount(20);
});

test('password confirmation is rate limited per user', function () {
    $user = User::query()->where('email', 'admin@admin.com')->firstOrFail();

    foreach (range(1, 6) as $_) {
        $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'yanlis'])->assertStatus(302);
    }

    $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'yanlis'])->assertStatus(429);
});

test('a dealer can keep only a limited number of assistant keys', function () {
    ShopSettings::save(['dealer_api_enabled' => true]);
    $account = Account::query()->create(['code' => 'SNR1', 'title' => 'Sınır Bayi', 'type' => CustomerType::Dealer]);
    $dealer = User::factory()->member()->create(['account_id' => $account->id]);
    $tokens = app(ApiTokenService::class);

    foreach (range(1, ApiTokenService::DEALER_MAX_TOKENS) as $i) {
        $tokens->createForDealer($dealer, "Anahtar {$i}", [DealerApiAbilities::READ]);
    }

    $this->actingAs($dealer)
        ->post(route('app.account.assistant.store'), ['name' => 'Fazla', 'abilities' => [DealerApiAbilities::READ]])
        ->assertSessionHas('toast.type', 'warning');

    expect($dealer->tokens()->count())->toBe(ApiTokenService::DEALER_MAX_TOKENS);
});
