<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Enums\Shop\ShippingPayer;
use App\Events\Shop\CatalogChangedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Panel\Shop\UpdateShippingSettingsRequest;
use App\Services\Shop\ShippingService;
use App\Services\Shop\ShopSettings;
use App\Support\Shop\Storefront;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kargo Yönetimi › Kargo Ayarları: genel kural (kargoyu kim öder), sabit ücret,
 * ücretsiz kargo eşiği, varsayılan ürün desisi ve vitrin açıkken mağaza müşterileri
 * kuralı (ShopSettings::SHIPPING_KEYS). Desi fiyatları Kargo Firmaları'nda; bayi
 * grubu ve bayi kendi kuralını taşıyabilir (ShippingTerms).
 */
class ShippingSettingsController extends Controller
{
    public function edit(ShippingService $shipping): Response
    {
        return Inertia::render('panel/shop/shipping/settings', [
            'settings' => array_intersect_key(ShopSettings::all(), array_flip(ShopSettings::SHIPPING_KEYS)),
            'payerOptions' => ShippingPayer::options(),
            'storefront' => Storefront::enabled(),
            // Sabit ücret yalnız aktif firma yokken kullanılır; ekranda hangi firmanın
            // tablosunun geçerli olduğu gösterilir.
            'activeCarrier' => $shipping->defaultCarrier()?->name,
        ]);
    }

    public function update(UpdateShippingSettingsRequest $request): RedirectResponse
    {
        ShopSettings::save($request->validated());

        CatalogChangedEvent::dispatch(null, 'settings', 'updated', __('kargo ayarlarını güncelledi.'), $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __('Kargo ayarları kaydedildi.')]);
    }
}
