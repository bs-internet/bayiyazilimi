<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Shop;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bayi paneli › Sözleşmeler: aktif sözleşmeler (Tanımlamalar → Sözleşmeler).
 * Ayrı bir bilgi sayfası kaydı yoktur; ödeme / üyelik formunda onaylatılan
 * ve genel sözleşmeler burada okunur.
 */
class ContractController extends Controller
{
    public function index(): RedirectResponse|Response
    {
        $first = $this->contracts()->first();

        if ($first === null) {
            return Inertia::render('app/shop/contracts/show', ['contract' => null]);
        }

        return to_route('app.shop.contracts.show', $first->slug);
    }

    public function show(string $slug): Response
    {
        // İç menü (sözleşme listesi) menü kaydından gelir (Sözleşmeler öğesinin alt öğeleri, ShopMenu).
        $contract = $this->contracts()->where('slug', $slug)->first() ?? abort(404);

        return Inertia::render('app/shop/contracts/show', [
            'contract' => [
                'title' => $contract->title,
                'content' => $contract->renderedContent(),
                'updated_at' => $contract->updated_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * @return Builder<Contract>
     */
    private function contracts(): Builder
    {
        return Contract::query()->active()->ordered()->orderBy('title');
    }
}
