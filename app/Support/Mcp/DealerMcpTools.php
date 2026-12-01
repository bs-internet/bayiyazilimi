<?php

declare(strict_types=1);

namespace App\Support\Mcp;

use App\Enums\Shop\OrderStatus;
use App\Support\Api\DealerApiAbilities;

/**
 * Bayi asistanının MCP araçları: bayinin kendi anahtarıyla /api/mcp'ye bağlanan
 * asistan bunları görür. Her araç bayi API'sine (/api/v1/me) iç istek atar; bayinin
 * hesabı dışında veri yoktur. Sipariş verilmez: asistan yalnız kayıtlı sepet hazırlar,
 * siparişi bayi panelden tamamlar.
 *
 * Eklentiler bayi araçları eklemek için `mcp.dealer_tools` filtresini kullanır (aynı biçim).
 */
final class DealerMcpTools
{
    /**
     * @return array<string, array{title: string, description: string, ability: ?string, readOnly: bool, schema: array<string, mixed>, request: callable(array<string, mixed>): array{0: string, 1: string, 2?: array<string, mixed>}}>
     */
    public static function all(): array
    {
        $string = fn (string $description, array $extra = []) => ['type' => 'string', 'description' => $description, ...$extra];
        $integer = fn (string $description, array $extra = []) => ['type' => 'integer', 'description' => $description, ...$extra];
        $object = fn (array $properties, array $required = []) => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false];
        $only = fn (array $args, array $keys) => array_filter(array_intersect_key($args, array_flip($keys)), fn ($v) => $v !== null && $v !== '');
        $paging = ['page' => $integer('Sayfa (1’den başlar)', ['minimum' => 1]), 'per_page' => $integer('Sayfa boyutu (en çok 100)', ['minimum' => 1, 'maximum' => 100])];

        $tools = [
            'get_my_account' => [
                'title' => 'Hesabım',
                'description' => 'Cari bakiye (borçlu / alacaklı), çalışma şekli; vadeli hesapta kredi limiti, kullanılabilir limit ve vadesi geçen borç (gösterim açıksa).',
                'ability' => DealerApiAbilities::READ, 'readOnly' => true,
                'schema' => $object([]),
                'request' => fn (array $a) => ['GET', 'v1/me'],
            ],
            'search_products' => [
                'title' => 'Ürün ara',
                'description' => 'Ürünleri ad, stok kodu ya da barkodla arar; size özel fiyat (KDV hariç ve dahil), stok ve sipariş adetleriyle.',
                'ability' => DealerApiAbilities::READ, 'readOnly' => true,
                'schema' => $object(['q' => $string('Ad, stok kodu ya da barkod'), 'category' => $string('Kategori slug'), ...$paging]),
                'request' => fn (array $a) => ['GET', 'v1/me/products', $only($a, ['q', 'category', 'page', 'per_page'])],
            ],
            'list_my_orders' => [
                'title' => 'Siparişlerim',
                'description' => 'Siparişleriniz (en yeni önce), durum, kargo ve fatura bilgisiyle.',
                'ability' => DealerApiAbilities::READ, 'readOnly' => true,
                'schema' => $object(['status' => $string('Sipariş durumu', ['enum' => array_column(OrderStatus::cases(), 'value')]), ...$paging]),
                'request' => fn (array $a) => ['GET', 'v1/me/orders', $only($a, ['status', 'page', 'per_page'])],
            ],
            'get_my_order' => [
                'title' => 'Sipariş',
                'description' => 'Sipariş numarasıyla kalemler, tutarlar, ödeme, kargo takibi ve fatura.',
                'ability' => DealerApiAbilities::READ, 'readOnly' => true,
                'schema' => $object(['number' => $string('Sipariş numarası')], ['number']),
                'request' => fn (array $a) => ['GET', 'v1/me/orders/'.rawurlencode((string) ($a['number'] ?? ''))],
            ],
            'get_my_statement' => [
                'title' => 'Cari ekstrem',
                'description' => 'Cari hareketler (ekstre), açılış / kapanış bakiyesi ve yaklaşan / geçen vadeler; tarih aralığıyla.',
                'ability' => DealerApiAbilities::READ, 'readOnly' => true,
                'schema' => $object(['from' => $string('Başlangıç (YYYY-AA-GG)'), 'to' => $string('Bitiş (YYYY-AA-GG)')]),
                'request' => fn (array $a) => ['GET', 'v1/me/transactions', $only($a, ['from', 'to'])],
            ],
            'prepare_cart' => [
                'title' => 'Sepet hazırla',
                'description' => 'Stok kodu / barkod ve adetlerden kayıtlı sepet hazırlar. Sipariş VERMEZ: kullanıcı sepeti panelde Kayıtlı Sepetler\'den yükleyip siparişi kendisi tamamlar. Eklenemeyen satırlar sebebiyle döner.',
                'ability' => DealerApiAbilities::CART, 'readOnly' => false,
                'schema' => $object([
                    'name' => $string('Sepet adı'),
                    'note' => $string('Not'),
                    'lines' => ['type' => 'array', 'description' => 'Satırlar', 'items' => $object(['sku' => $string('Stok kodu ya da barkod'), 'quantity' => $integer('Adet', ['minimum' => 1])], ['sku', 'quantity'])],
                ], ['lines']),
                'request' => fn (array $a) => ['POST', 'v1/me/carts', $a],
            ],
        ];

        $extra = hooks()->apply('mcp.dealer_tools', []);

        return [...$tools, ...(is_array($extra) ? $extra : [])];
    }
}
