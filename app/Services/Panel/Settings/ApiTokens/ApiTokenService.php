<?php

declare(strict_types=1);

namespace App\Services\Panel\Settings\ApiTokens;

use App\Events\Panel\Settings\ApiTokens\ApiTokenCreatedEvent;
use App\Events\Panel\Settings\ApiTokens\ApiTokenRevokedEvent;
use App\Exceptions\Shop\ShopException;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Api\ApiAbilities;
use App\Support\Api\DealerApiAbilities;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * REST API anahtarları: yöneticilerin anahtarlarını listeler, oluşturur ve
 * iptal eder. Anahtar oluşturan yöneticiye aittir; API o kullanıcı olarak
 * çalışır. Düz anahtar yalnız oluşturulduğunda döner (veritabanında özeti durur).
 */
class ApiTokenService
{
    /** Bir bayinin aynı anda geçerli asistan anahtarı sayısı. */
    public const DEALER_MAX_TOKENS = 10;

    /**
     * Tüm yöneticilerin anahtarları (sahibiyle), en yeni önce.
     *
     * @return Collection<int, PersonalAccessToken>
     */
    public function all(): Collection
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', User::query()->withTrashed()->admin()->select('id'))
            ->with(['tokenable' => fn ($query) => $query->withTrashed()])
            ->latest()
            ->get();
    }

    /**
     * @param  list<string>  $abilities
     * @return array{token: PersonalAccessToken, plain: string}
     */
    public function create(User $owner, string $name, array $abilities, ?CarbonImmutable $expiresAt): array
    {
        $abilities = array_values(array_intersect(ApiAbilities::keys(), $abilities));

        $result = $owner->createToken($name, $abilities, $expiresAt?->endOfDay());

        /** @var PersonalAccessToken $token */
        $token = $result->accessToken;

        event(new ApiTokenCreatedEvent($token, $owner));

        return ['token' => $token, 'plain' => $result->plainTextToken];
    }

    /**
     * Bayinin kendi anahtarı (Hesabım → Yapay Zekâ Asistanı): yalnız bayi yetkileri,
     * en çok 1 yıl geçerli.
     *
     * @param  list<string>  $abilities
     * @return array{token: PersonalAccessToken, plain: string}
     */
    public function createForDealer(User $owner, string $name, array $abilities): array
    {
        $active = PersonalAccessToken::query()
            ->where('tokenable_type', $owner->getMorphClass())
            ->where('tokenable_id', $owner->getKey())
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->count();

        if ($active >= self::DEALER_MAX_TOKENS) {
            throw new ShopException(__('En çok :count asistan anahtarı açılabilir; kullanmadığınız bir anahtarı silin.', ['count' => self::DEALER_MAX_TOKENS]));
        }

        $abilities = array_values(array_intersect(DealerApiAbilities::keys(), $abilities));
        $result = $owner->createToken($name, $abilities, now()->addYear()->endOfDay());

        event(new ApiTokenCreatedEvent($result->accessToken, $owner));

        return ['token' => $result->accessToken, 'plain' => $result->plainTextToken];
    }

    /** @return Collection<int, PersonalAccessToken> bayinin kendi anahtarları */
    public function ownedBy(User $owner): Collection
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', $owner->getMorphClass())
            ->where('tokenable_id', $owner->getKey())
            ->latest()
            ->get();
    }

    public function revoke(PersonalAccessToken $token, User $causer): void
    {
        $token->loadMissing(['tokenable' => fn ($query) => $query->withTrashed()]);
        $owner = $token->tokenable instanceof User ? $token->tokenable->name : null;
        $id = (string) $token->getKey();
        $name = (string) $token->name;

        $token->delete();

        event(new ApiTokenRevokedEvent($id, $name, $owner, $causer));
    }
}
