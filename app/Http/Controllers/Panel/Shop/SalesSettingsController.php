<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Events\Shop\CatalogChangedEvent;
use App\Http\Controllers\Controller;
use App\Services\Shop\ShopSettings;
use App\Support\Money;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\PaymentRegistry;
use App\Support\Payments\PaymentRules;
use App\Support\Shop\Storefront;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Satış ve Ödeme › Satış Ayarları: fiyat gösterimi, teklif geçerlilik ve iade süreleri,
 * kart ekranı önizlemesi (ShopSettings::SALES_KEYS) ve ödeme yöntemlerinin en düşük
 * sipariş tutarı (`payment_min_amounts`, PaymentRules).
 */
class SalesSettingsController extends Controller
{
    public function edit(PaymentRegistry $payments): Response
    {
        $mins = PaymentRules::minAmounts();

        return Inertia::render('panel/shop/sales/settings', [
            'settings' => array_intersect_key(ShopSettings::all(), array_flip(ShopSettings::SALES_KEYS)),
            // Ziyaretçi / müşteri fiyat gösterimi yalnız vitrinde anlamlı; yoksa alan gizli.
            'storefront' => Storefront::enabled(),
            'currency' => Money::baseCode(),
            'methods' => array_values(array_map(fn (PaymentGateway $g) => [
                'key' => $g->key(),
                'label' => $g->label(),
                'min_amount' => isset($mins[$g->key()]) ? Money::str($mins[$g->key()]) : null,
            ], $payments->all())),
        ]);
    }

    public function update(Request $request, PaymentRegistry $payments): RedirectResponse
    {
        $storefront = Storefront::enabled();

        $data = $request->validate([
            // Vitrin yokken alan formda yoktur; kayıtlı değere dokunulmaz.
            'price_display' => $storefront ? ['required', Rule::in(['gross', 'net'])] : ['exclude'],
            'dealer_price_display' => ['required', Rule::in(['gross', 'net'])],
            'quote_valid_days' => ['required', 'integer', 'min:1', 'max:365'],
            'return_days' => ['required', 'integer', 'min:0', 'max:365'],
            'order_notification_email' => ['nullable', 'email', 'max:255'],
            'card_preview_enabled' => ['sometimes', 'boolean'],
            'min_amounts' => ['sometimes', 'array'],
            'min_amounts.*' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ], [], [
            'min_amounts.*' => __('en düşük tutar'),
            'order_notification_email' => __('bildirim e-postası'),
            'price_display' => __('fiyat gösterimi'),
            'dealer_price_display' => __('bayi fiyat gösterimi'),
            'quote_valid_days' => __('teklif geçerlilik süresi'),
            'return_days' => __('iade talebi süresi'),
            'card_preview_enabled' => __('kart ekranı önizlemesi'),
        ]);

        if (array_key_exists('card_preview_enabled', $data)) {
            $data['card_preview_enabled'] = (bool) $data['card_preview_enabled'];
        }

        // Boş ya da 0: o yöntemde sınır yok. Formda yoksa kayıtlı değere dokunulmaz.
        if (array_key_exists('min_amounts', $data)) {
            $mins = [];

            foreach ($data['min_amounts'] ?? [] as $key => $value) {
                if ($payments->has((string) $key) && is_numeric($value) && Money::decimal((string) $value)->isPositive()) {
                    $mins[$key] = Money::str((string) $value);
                }
            }

            $data['payment_min_amounts'] = json_encode($mins, JSON_THROW_ON_ERROR);
            unset($data['min_amounts']);
        }

        ShopSettings::save($data);

        CatalogChangedEvent::dispatch(null, 'settings', 'updated', __('satış ayarlarını güncelledi.'), $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __('Satış ayarları kaydedildi.')]);
    }
}
