<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Dealer;

use App\Enums\Shop\OrderStatus;
use App\Http\Controllers\Api\V1\Concerns\ListsForSync;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\Shop\PriceCalculator;
use App\Services\Shop\SavedCartService;
use App\Support\Ledger\LedgerPresenter;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Bayi API'si (/api/v1/me): bayinin kendi hesabı. `bind_account` sayesinde sipariş,
 * cari hareket ve kayıtlı sepet sorguları yalnız bu hesabı görür; ürün fiyatları
 * bayinin kendi fiyatıdır (PriceCalculator oturumdaki bayiye göre hesaplar).
 * Bayi Sipariş ver ekranında ne görüyorsa burada da onu görür.
 */
class DealerController extends Controller
{
    use ListsForSync;

    public function summary(Request $request, LedgerPresenter $ledger): JsonResponse
    {
        $account = $this->account($request);

        return response()->json(['data' => [
            'code' => $account->code,
            'title' => $account->title,
            'currency' => Money::baseCode(),
            'discount_rate' => $account->discount_rate === null ? null : (string) $account->discount_rate,
            'ledger' => $this->plain($ledger->summary($account, admin: false)),
        ]]);
    }

    public function products(Request $request, PriceCalculator $prices): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $q = trim((string) ($filters['q'] ?? ''));
        $category = isset($filters['category']) ? Category::query()->where('slug', $filters['category'])->first() : null;
        $currency = Money::base();

        $page = Product::query()
            ->visible()
            ->when($q !== '', fn ($query) => $query->search($q)->orderByRaw('case when sku like ? then 0 else 1 end', [$q.'%']))
            ->when($category !== null, fn ($query) => $query->whereIn('category_id', $category->descendantIds()))
            ->with(['brand:id,name', 'category:id,name,slug', 'currency'])
            ->orderBy('name')
            ->paginate($this->perPage($filters))
            ->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(function (Product $p) use ($prices, $currency): array {
                $priced = $p->showsPrice() && $p->price->isPositive();

                return [
                    'sku' => $p->sku,
                    'barcode' => $p->barcode,
                    'name' => $p->name,
                    'brand' => $p->brand?->name,
                    'category' => $p->category?->name,
                    'unit' => $p->unit,
                    // Bayinin fiyatı (iskontolu), ana para biriminde.
                    'price' => $priced ? Money::str($prices->net($p, $currency)) : null,
                    'price_with_tax' => $priced ? Money::str($prices->gross($p, $currency)) : null,
                    'tax_rate' => (string) $p->tax_rate,
                    'currency' => $currency->code,
                    'stock' => $p->track_stock ? $p->stock : null,
                    'min_qty' => $p->min_qty,
                    'max_qty' => $p->max_qty,
                    'purchasable' => $p->isPurchasable(),
                ];
            })->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function orders(Request $request): AnonymousResourceCollection
    {
        $filters = $this->listFilters($request, ['status' => ['nullable', Rule::enum(OrderStatus::class)]]);

        return OrderResource::collection(
            Order::query()
                ->with(OrderResource::relations())
                ->when($filters['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
                ->latest()
                ->paginate($this->perPage($filters))
                ->withQueryString(),
        );
    }

    public function order(Order $order): OrderResource
    {
        return new OrderResource($order->load(OrderResource::relations()));
    }

    public function transactions(Request $request, LedgerPresenter $ledger): JsonResponse
    {
        $filters = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $data = $ledger->forAccount($this->account($request), $filters['from'] ?? null, $filters['to'] ?? null);

        return response()->json(['data' => $this->plain([
            'currency' => $data['currency'],
            'summary' => $data['summary'],
            'dues' => $data['dues'],
            'statement' => $data['statement'],
        ])]);
    }

    public function storeCart(Request $request, SavedCartService $carts): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.sku' => ['required', 'string', 'max:100'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [], ['lines' => __('satırlar'), 'lines.*.sku' => __('stok kodu'), 'lines.*.quantity' => __('adet')]);

        $result = $carts->createFromLines(
            $request->user(),
            (string) ($data['name'] ?? __('Asistan sepeti :date', ['date' => now()->format('d.m.Y H:i')])),
            $data['note'] ?? null,
            array_map(fn (array $line): array => ['code' => $line['sku'], 'quantity' => (int) $line['quantity']], $data['lines']),
        );

        return response()->json([
            'data' => [
                'saved_cart' => $result['saved'] === null ? null : ['id' => $result['saved']->id, 'name' => $result['saved']->name],
                'added' => $result['added'],
                'failed' => $result['failed'],
                'message' => $result['saved'] === null
                    ? __('Hiçbir ürün eklenemedi; kayıtlı sepet açılmadı.')
                    : __('Kayıtlı sepet hazırlandı. Siparişi vermek için Kayıtlı Sepetler\'den sepete yükleyin.'),
            ],
        ], $result['saved'] === null ? 422 : 201);
    }

    private function account(Request $request): Account
    {
        return Account::query()->findOrFail($request->user()->account_id);
    }

    /**
     * Tutar nesneleri (BigDecimal) JSON'da metin olur.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function plain(array $data): array
    {
        return json_decode((string) json_encode($data), true);
    }
}
