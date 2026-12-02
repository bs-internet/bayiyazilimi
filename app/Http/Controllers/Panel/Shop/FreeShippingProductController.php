<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Services\Panel\Shop\ProductService;
use App\Support\Pagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kargo Yönetimi › Ücretsiz Kargolu Ürünler: işaretli ürünler listesi ve ürün
 * düzenleme ekranına gitmeden arayıp ekleme / çıkarma. Ürünün "ücretsiz kargo"
 * işaretini değiştirir (ProductService::setFreeShipping).
 */
class FreeShippingProductController extends Controller
{
    private const SEARCH_LIMIT = 20;

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $term = trim($request->string('q')->toString());

        $products = Product::query()->where('free_shipping', true)
            ->orderBy('name')
            ->paginate(Pagination::PER_PAGE, ['id', 'sku', 'name', 'status'])
            ->withQueryString()
            ->through(fn (Product $p) => [
                ...$this->row($p),
                'url' => $user->can('panel.shop.products.edit') ? route('panel.shop.products.edit', $p) : null,
            ]);

        return Inertia::render('panel/shop/shipping/free-products', [
            'products' => $products,
            'q' => $term,
            // Arama sonuçları: yalnız henüz işaretli olmayan ürünler.
            'results' => mb_strlen($term) >= 2
                ? Product::query()->search($term)->where('free_shipping', false)
                    ->orderBy('name')->limit(self::SEARCH_LIMIT)->get(['id', 'sku', 'name', 'status'])
                    ->map(fn (Product $p) => $this->row($p))->all()
                : [],
        ]);
    }

    public function store(Request $request, ProductService $service): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'string', Rule::exists('products', 'id')->whereNull('deleted_at')],
        ]);

        $product = Product::query()->findOrFail($data['product_id']);
        $service->setFreeShipping($product, true, $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __(':name ücretsiz kargolu ürünlere eklendi.', ['name' => $product->name])]);
    }

    public function destroy(Request $request, Product $product, ProductService $service): RedirectResponse
    {
        $service->setFreeShipping($product, false, $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __(':name ücretsiz kargolu ürünlerden çıkarıldı.', ['name' => $product->name])]);
    }

    /**
     * @return array{id: string, sku: string, name: string, status: string}
     */
    private function row(Product $p): array
    {
        return ['id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'status' => $p->status->value];
    }
}
