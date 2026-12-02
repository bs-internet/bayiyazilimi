<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Enums\Shop\CustomerType;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\DealerGroup;
use App\Models\Product;
use App\Models\User;
use App\Support\Shop\OverviewSummaries;
use App\Support\Shop\ShippingTerms;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kargo Yönetimi giriş sayfası: bölüm kartları (Kargo Ayarları, Kargo Firmaları,
 * eklentilerin ekranları) ve genelden ayrılan kurallar: kendi kargo kuralı olan
 * bayi grupları ve bayiler, ücretsiz kargolu ürünler. Her liste yalnız ilgili
 * ekranı görebilen yöneticiye gönderilir.
 *
 * Eklentiler kart özeti için `panel.shop.shipping.summaries` filtresine
 * `[menü anahtarı => ['text' => string, 'warning' => bool]]` yazar.
 */
class ShippingOverviewController extends Controller
{
    private const LIST_LIMIT = 50;

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $hasRule = fn (Builder $q) => $q->whereNotNull('shipping_payer')->orWhereNotNull('free_shipping_threshold');

        $groups = $user->can('panel.shop.dealer-groups.index')
            ? DealerGroup::query()->where($hasRule)->withCount('accounts')->orderBy('name')->get()->map(fn (DealerGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'rule' => ShippingTerms::summary($g),
                'dealers_count' => $g->accounts_count,
            ])->all()
            : null;

        $dealers = null;
        if ($user->can('panel.members.index')) {
            $query = Account::query()->where('type', CustomerType::Dealer->value)->where($hasRule);
            $dealers = [
                'total' => (clone $query)->count(),
                'items' => $query->with(['dealerGroup:id,name', 'users' => fn ($q) => $q->select('id', 'account_id')->orderBy('created_at')])
                    ->orderBy('title')->limit(self::LIST_LIMIT)->get()
                    ->map(fn (Account $a) => [
                        'id' => $a->id,
                        'code' => $a->code,
                        'title' => $a->title,
                        'group' => $a->dealerGroup?->name,
                        'rule' => ShippingTerms::summary($a),
                        'url' => ($member = $a->users->first()) ? route('panel.members.show', $member) : null,
                    ])->all(),
            ];
        }

        $products = null;
        if ($user->can('panel.shop.products.index')) {
            $query = Product::query()->where('free_shipping', true);
            $products = [
                'total' => (clone $query)->count(),
                'items' => $query->orderBy('name')->limit(self::LIST_LIMIT)->get(['id', 'name', 'sku'])
                    ->map(fn (Product $p) => [
                        'id' => $p->id,
                        'name' => $p->name,
                        'sku' => $p->sku,
                        'url' => $user->can('panel.shop.products.edit') ? route('panel.shop.products.edit', $p) : null,
                    ])->all(),
            ];
        }

        $summaries = hooks()->apply('panel.shop.shipping.summaries', OverviewSummaries::shipping());

        return Inertia::render('panel/shop/shipping/index', [
            'summaries' => collect($summaries)->map(fn ($s) => [
                'text' => (string) ($s['text'] ?? ''),
                'warning' => (bool) ($s['warning'] ?? false),
            ])->all(),
            'general' => ShippingTerms::general()->payer->label(),
            'groups' => $groups,
            'dealers' => $dealers,
            'products' => $products,
            'limit' => self::LIST_LIMIT,
        ]);
    }
}
