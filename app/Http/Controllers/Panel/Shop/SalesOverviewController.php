<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Http\Controllers\Controller;
use App\Support\Shop\OverviewSummaries;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Satış ve Ödeme giriş sayfası: bölüm kartları (Satış Ayarları, Cari Ayarları,
 * Banka Hesapları, Vergi Oranları ve eklentilerin ekranları).
 *
 * Eklentiler kart özeti için `panel.shop.sales.summaries` filtresine
 * `[menü anahtarı => ['text' => string, 'warning' => bool]]` yazar.
 */
class SalesOverviewController extends Controller
{
    public function index(): Response
    {
        $summaries = hooks()->apply('panel.shop.sales.summaries', OverviewSummaries::sales());

        return Inertia::render('panel/shop/sales/index', [
            'summaries' => collect($summaries)->map(fn ($s) => [
                'text' => (string) ($s['text'] ?? ''),
                'warning' => (bool) ($s['warning'] ?? false),
            ])->all(),
        ]);
    }
}
