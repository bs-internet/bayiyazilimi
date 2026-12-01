<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * Bayinin (üye) kendi API / MCP anahtarının yetkileri. Yönetici anahtarlarının
 * yetkilerinden (ApiAbilities) ayrıdır: bayi anahtarı yalnız /api/v1/me uçlarına
 * ve bayi MCP araçlarına girer, her sorgu bayinin hesabıyla sınırlıdır.
 */
final class DealerApiAbilities
{
    public const READ = 'dealer:read';

    public const CART = 'dealer:cart';

    /** @return array<string, string> */
    public static function all(): array
    {
        return [
            self::READ => __('Hesabımı, siparişlerimi, cari hareketlerimi, ürün fiyat ve stoklarını okuma'),
            self::CART => __('Kayıtlı sepet hazırlama (sipariş vermez)'),
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (string $key): array => ['value' => $key, 'label' => self::all()[$key]], self::keys());
    }
}
