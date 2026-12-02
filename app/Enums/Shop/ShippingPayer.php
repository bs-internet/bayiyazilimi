<?php

declare(strict_types=1);

namespace App\Enums\Shop;

use App\Support\Money;
use Brick\Math\BigNumber;
use Closure;

/**
 * Kargo ücretini kim öder: siparişe eklenir (alıcı sipariş tutarıyla öder),
 * gönderen öder (ücretsiz) ya da alıcı ödemeli (teslimatta kargo firmasına).
 */
enum ShippingPayer: string
{
    /** Ücret desi tablosundan hesaplanır, sipariş toplamına eklenir. */
    case Buyer = 'buyer';
    /** Kargoyu satıcı öder: sipariş toplamına kargo eklenmez. */
    case Seller = 'seller';
    /** Alıcı ödemeli: sipariş toplamına eklenmez, alıcı teslimatta öder. */
    case Receiver = 'receiver';

    public function label(): string
    {
        return match ($this) {
            self::Buyer => __('Siparişe eklenir'),
            self::Seller => __('Ücretsiz (biz öderiz)'),
            self::Receiver => __('Alıcı ödemeli'),
        };
    }

    /** Ücret siparişe eklenir mi? */
    public function charges(): bool
    {
        return $this === self::Buyer;
    }

    /**
     * Ekranda / e-postada kargo satırı: alıcı ödemeliyse "Alıcı ödemeli", ücret
     * yoksa "Ücretsiz", varsa biçimlenmiş tutar.
     *
     * @param  Closure(BigNumber): string  $format
     */
    public function display(BigNumber|int|string|null $fee, Closure $format): string
    {
        if ($this === self::Receiver) {
            return __('Alıcı ödemeli');
        }

        $fee = Money::decimal($fee ?? 0);

        return $fee->isPositive() ? $format($fee) : __('Ücretsiz');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $p) => ['value' => $p->value, 'label' => $p->label()], self::cases());
    }
}
