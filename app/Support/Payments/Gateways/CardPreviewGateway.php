<?php

declare(strict_types=1);

namespace App\Support\Payments\Gateways;

use App\Exceptions\Shop\ShopException;
use App\Models\Payment;
use App\Services\Shop\ShopSettings;
use App\Support\Payments\CardDetails;
use App\Support\Payments\CardFormGateway;
use App\Support\Payments\HostedCardGateway;
use App\Support\Payments\PaymentContext;
use App\Support\Payments\PaymentRegistry;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kart ekranı önizlemesi: sanal pos bağlanmadan önce kartla ödeme akışını (ödeme
 * formu → kart ekranı) göstermek için. Satış Ayarları'ndan açılır, varsayılan kapalı.
 *
 * Hiçbir zaman ödeme almaz: "Ödeme Yap" kartı doğrular ama sağlayıcıya gitmez,
 * müşteriyi uyarıyla kart ekranına geri döndürür. Sipariş ödeme alınınca açıldığı için
 * (CardCheckout) hiç sipariş oluşmaz; bekleyen ödeme kaydı süresi dolunca kapanır.
 * Gerçek sanal pos sürücüsü kurulunca kapatılır.
 */
final class CardPreviewGateway extends CardFormGateway
{
    public const KEY = 'card_preview';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Kredi / Banka Kartı');
    }

    public function notice(): ?string
    {
        return __('Kartla ödeme henüz devreye alınmadı; bu ekran önizlemedir ve kartınızdan çekim yapılmaz.');
    }

    protected function configured(): bool
    {
        return ShopSettings::bool('card_preview_enabled');
    }

    /**
     * Gerçek bir kart sürücüsü (sanal pos) sunuluyorsa önizleme gizlenir: ödeme ekranında
     * iki "Kredi / Banka Kartı" görünmesin. Ayar açık kalsa da sanal pos kapanınca geri gelir.
     */
    public function available(PaymentContext $context): bool
    {
        if (! parent::available($context)) {
            return false;
        }

        foreach (app(PaymentRegistry::class)->all() as $gateway) {
            if ($gateway instanceof HostedCardGateway && ! $gateway instanceof self && $gateway->available($context)) {
                return false;
            }
        }

        return true;
    }

    public function charge(Payment $payment, CardDetails $card, Request $request): Response
    {
        return back()->with('toast', ['type' => 'warning', 'message' => __('Kartla ödeme henüz devreye alınmadı; kartınızdan çekim yapılmadı ve sipariş oluşturulmadı. Ödeme formuna dönüp başka bir ödeme yöntemi seçebilirsiniz.')]);
    }

    public function handleCallback(Request $request): Response
    {
        abort(404);
    }

    public function handleReturn(Request $request): Response
    {
        abort(404);
    }

    public function installments(BigDecimal $amount, string $currency, ?string $bin = null): array
    {
        return ['card' => null, 'rows' => []];
    }

    public function refund(Payment $payment, BigDecimal $amount): void
    {
        throw new ShopException(__('Önizleme ödemesi iade edilemez; bu yöntemle ödeme alınmaz.'));
    }
}
