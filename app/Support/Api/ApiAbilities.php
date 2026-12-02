<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Models\User;

/**
 * REST API anahtarlarının yetkileri (Sanctum "abilities"). Her uç nokta
 * `abilities:{yetki}` ara katmanıyla bunlardan birini ister. Eklentiler kendi
 * uç noktalarının yetkilerini `api.abilities` filtresiyle ekler
 * (anahtar => Türkçe etiket); anahtar ekranı listeyi buradan kurar.
 */
final class ApiAbilities
{
    public const PRODUCTS_READ = 'products:read';

    public const PRODUCTS_WRITE = 'products:write';

    public const STOCK_WRITE = 'stock:write';

    public const ORDERS_READ = 'orders:read';

    public const ORDERS_WRITE = 'orders:write';

    public const ACCOUNTS_READ = 'accounts:read';

    public const LEDGER_WRITE = 'ledger:write';

    public const CATALOG_WRITE = 'catalog:write';

    public const ACCOUNTS_WRITE = 'accounts:write';

    public const WEBHOOKS_MANAGE = 'webhooks:manage';

    /** API yetkisi => panelde aynı işi yapan rotanın izni. */
    private const PERMISSIONS = [
        self::PRODUCTS_READ => 'panel.shop.products.index',
        self::PRODUCTS_WRITE => 'panel.shop.products.update',
        self::STOCK_WRITE => 'panel.shop.stock.adjust',
        self::ORDERS_READ => 'panel.shop.orders.index',
        self::ORDERS_WRITE => 'panel.shop.orders.status',
        self::ACCOUNTS_READ => 'panel.shop.ledger.index',
        self::LEDGER_WRITE => 'panel.shop.ledger.adjust',
        self::CATALOG_WRITE => 'panel.shop.categories.update',
        self::ACCOUNTS_WRITE => 'panel.members.store',
        self::WEBHOOKS_MANAGE => 'panel.settings.api-tokens.store',
    ];

    /**
     * Tüm yetkiler: anahtar => etiket (çekirdek + eklentiler).
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        $core = [
            self::PRODUCTS_READ => __('Ürünleri okuma'),
            self::PRODUCTS_WRITE => __('Ürün ekleme, güncelleme, silme ve toplu fiyat'),
            self::STOCK_WRITE => __('Stok miktarı yazma'),
            self::ORDERS_READ => __('Siparişleri okuma'),
            self::ORDERS_WRITE => __('Sipariş oluşturma, düzenleme, durum, fatura bilgisi ve ödeme bağlantısı'),
            self::ACCOUNTS_READ => __('Cari hesapları okuma'),
            self::LEDGER_WRITE => __('Cari hareket yazma (tahsilat, dekont)'),
            self::CATALOG_WRITE => __('Kategori ve marka yazma'),
            self::ACCOUNTS_WRITE => __('Cari hesap (bayi) oluşturma ve güncelleme'),
            self::WEBHOOKS_MANAGE => __('Webhook adreslerini yönetme'),
        ];

        $extra = hooks()->apply('api.abilities', []);

        return [...$core, ...(is_array($extra) ? $extra : [])];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * Kullanıcının anahtara verebileceği yetkiler: panelde aynı işi yapma izni
     * olanlar. Eşlemesi olmayan (eklentinin eklediği) yetkiler serbesttir.
     *
     * @return list<string>
     */
    public static function grantableBy(User $user): array
    {
        return array_values(array_filter(
            self::keys(),
            fn (string $ability): bool => self::allowedFor($user, $ability),
        ));
    }

    /**
     * Kullanıcı bu yetkiyi şu an kullanabilir mi: panelde aynı işi yapma izni
     * hâlâ var mı (rolü değişmiş olabilir). Eşlemesi olmayan yetki serbesttir.
     */
    public static function allowedFor(User $user, string $ability): bool
    {
        return ! isset(self::PERMISSIONS[$ability]) || $user->can(self::PERMISSIONS[$ability]);
    }

    /**
     * Seçenek listesi (anahtar ekranı): kullanıcının verebileceği yetkiler.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(User $user): array
    {
        $labels = self::all();

        return array_map(
            fn (string $value): array => ['value' => $value, 'label' => (string) $labels[$value]],
            self::grantableBy($user),
        );
    }
}
