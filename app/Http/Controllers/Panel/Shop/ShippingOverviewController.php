<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Http\Controllers\Controller;
use App\Support\Shop\OverviewSummaries;
use App\Support\Shop\ShippingTerms;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kargo Yönetimi giriş sayfası: bölüm kartları (Kargo Ayarları, Kargo Firmaları,
 * bayi grubu / bayi kuralları, ücretsiz kargolu ürünler, eklentilerin ekranları).
 *
 * Eklentiler kart özeti için `panel.shop.shipping.summaries` filtresine
 * `[menü anahtarı => ['text' => string, 'warning' => bool]]` yazar.
 */
class ShippingOverviewController extends Controller
{
    public function index(): Response
    {
        $summaries = hooks()->apply('panel.shop.shipping.summaries', OverviewSummaries::shipping());

        return Inertia::render('panel/shop/shipping/index', [
            'summaries' => collect($summaries)->map(fn ($s) => [
                'text' => (string) ($s['text'] ?? ''),
                'warning' => (bool) ($s['warning'] ?? false),
            ])->all(),
            'general' => ShippingTerms::general()->payer->label(),
        ]);
    }
}
