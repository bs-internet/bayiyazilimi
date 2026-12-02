<?php

declare(strict_types=1);

namespace App\Support\Shop;

use App\Enums\Shop\ShippingPayer;
use App\Models\Account;
use App\Models\DealerGroup;
use App\Models\User;
use App\Services\Shop\ShopSettings;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Bir hesabın geçerli kargo kuralı: bayiye özel değer, yoksa bayi grubunun
 * değeri, yoksa Kargo Ayarları'ndaki genel kural. Bayi olmayan hesap (vitrin
 * müşterisi) ve ziyaretçi genel kuralı kullanır.
 *
 * - `payer`: kargoyu kim öder (siparişe eklenir / ücretsiz / alıcı ödemeli).
 * - `threshold`: ücretsiz kargo eşiği (ana para biriminde, KDV dahil; 0 = eşik yok).
 */
final readonly class ShippingTerms
{
    public function __construct(
        public ShippingPayer $payer,
        public BigDecimal $threshold,
    ) {}

    /** Kargo Ayarları'ndaki genel kural. */
    public static function general(): self
    {
        return new self(
            ShippingPayer::tryFrom((string) ShopSettings::get('shipping_payer')) ?? ShippingPayer::Buyer,
            Money::max(0, Money::round(ShopSettings::get('free_shipping_threshold') ?: 0)),
        );
    }

    public static function for(?Account $account): self
    {
        $general = self::general();

        if ($account === null || ! $account->isDealer()) {
            return self::retail($general);
        }

        $group = $account->dealerGroup;
        $pick = fn (string $key) => $account->getAttribute($key) ?? $group?->getAttribute($key);
        $threshold = $pick('free_shipping_threshold');

        return new self(
            ShippingPayer::tryFrom((string) $pick('shipping_payer')) ?? $general->payer,
            $threshold !== null ? Money::max(0, Money::round($threshold)) : $general->threshold,
        );
    }

    /**
     * Vitrin açıkken ziyaretçi ve mağaza müşterisi (bayi olmayan) için ayrı kural
     * (Kargo Ayarları › Mağaza müşterileri); boş alan genel kuraldan gelir.
     */
    private static function retail(self $general): self
    {
        if (! Storefront::enabled()) {
            return $general;
        }

        $threshold = (string) ShopSettings::get('retail_free_shipping_threshold');

        return new self(
            ShippingPayer::tryFrom((string) ShopSettings::get('retail_shipping_payer')) ?? $general->payer,
            $threshold !== '' ? Money::max(0, Money::round($threshold)) : $general->threshold,
        );
    }

    /** Siparişi veren kullanıcının (bayi ise hesabının) kuralı. */
    public static function forUser(?User $user): self
    {
        if ($user === null || ! $user->user_type->isMember() || $user->account_id === null) {
            return self::retail(self::general());
        }

        $user->loadMissing('account.dealerGroup');

        return self::for($user->account);
    }

    /** Giriş yapmış kullanıcının kuralı (sepet, ödeme ekranı). */
    public static function forViewer(): self
    {
        $user = Auth::user();

        return self::forUser($user instanceof User ? $user : null);
    }

    /**
     * Bayi grubu (boş = genel kural) ya da bayi (boş = gruptan) formu doğrulama kuralları.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'shipping_payer' => ['nullable', Rule::enum(ShippingPayer::class)],
            'free_shipping_threshold' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    /**
     * Formdan gelen değerler: boş metin → null, virgüllü sayı → nokta.
     *
     * @param  array<string, mixed>  $input
     * @return array{shipping_payer?: ?string, free_shipping_threshold?: ?string}
     */
    public static function normalize(array $input): array
    {
        $out = [];

        if (array_key_exists('shipping_payer', $input)) {
            $out['shipping_payer'] = $input['shipping_payer'] === '' ? null : $input['shipping_payer'];
        }

        if (array_key_exists('free_shipping_threshold', $input)) {
            $value = $input['free_shipping_threshold'];
            $out['free_shipping_threshold'] = is_string($value) ? (trim($value) === '' ? null : str_replace(',', '.', $value)) : $value;
        }

        return $out;
    }

    /**
     * Kayıtlı ham değerler (formda boş = gruptan / genel kuraldan).
     *
     * @return array{shipping_payer: ?string, free_shipping_threshold: ?string}
     */
    public static function raw(Account|DealerGroup|null $model): array
    {
        return [
            'shipping_payer' => $model?->shipping_payer,
            'free_shipping_threshold' => $model?->free_shipping_threshold !== null ? Money::str($model->free_shipping_threshold) : null,
        ];
    }

    /** Kısa özet: "Alıcı ödemeli", "Ücretsiz (biz öderiz)", "Siparişe eklenir · 5.000 ₺ üzeri ücretsiz". */
    public static function summary(Account|DealerGroup $model): ?string
    {
        $payer = ShippingPayer::tryFrom((string) $model->shipping_payer);
        $threshold = $model->free_shipping_threshold;
        $parts = [];

        if ($payer !== null) {
            $parts[] = $payer->label();
        }

        if ($threshold !== null && ($payer === null || $payer->charges())) {
            $parts[] = Money::decimal($threshold)->isPositive()
                ? __(':amount üzeri ücretsiz', ['amount' => Money::format($threshold)])
                : __('eşik yok');
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'shipping_payer' => __('kargo ücreti'),
            'free_shipping_threshold' => __('ücretsiz kargo eşiği'),
        ];
    }
}
