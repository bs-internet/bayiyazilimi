<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Enums\Shop\CustomerType;
use App\Enums\Shop\ShippingPayer;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\DealerGroup;
use App\Models\User;
use App\Services\Panel\Shop\DealerService;
use App\Support\Pagination;
use App\Support\Shop\ShippingTerms;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kargo Yönetimi › Bayi Grubu Kuralları ve Bayiye Özel Kurallar: kargoyu kim öder ve
 * ücretsiz kargo eşiği, bayi grubu / bayi ekranına gitmeden. Boş alan = üst kural
 * (bayide gruptan, grupta Kargo Ayarları'ndan).
 */
class ShippingRuleController extends Controller
{
    private const SEARCH_LIMIT = 20;

    public function groups(): Response
    {
        return Inertia::render('panel/shop/shipping/groups', [
            'groups' => DealerGroup::query()->withCount('accounts')->orderBy('name')->get()->map(fn (DealerGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'dealers_count' => $g->accounts_count,
                'rule' => ShippingTerms::summary($g),
                'shipping' => ShippingTerms::raw($g),
            ])->all(),
            'general' => ShippingTerms::general()->payer->label(),
            'shippingOptions' => ShippingPayer::options(),
        ]);
    }

    public function updateGroup(Request $request, DealerGroup $dealerGroup, DealerService $dealers): RedirectResponse
    {
        $dealers->setShippingTerms($dealerGroup, $this->validated($request), $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __(':name grubunun kargo kuralı kaydedildi.', ['name' => $dealerGroup->name])]);
    }

    public function dealers(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $term = trim($request->string('q')->toString());
        $hasRule = fn (Builder $q) => $q->whereNotNull('shipping_payer')->orWhereNotNull('free_shipping_threshold');
        $row = fn (Account $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'title' => $a->title,
            'group' => $a->dealerGroup?->name,
            'rule' => ShippingTerms::summary($a),
            'shipping' => ShippingTerms::raw($a),
            'url' => $user->can('panel.members.show') && ($member = $a->users->first()) ? route('panel.members.show', $member) : null,
        ];
        $with = ['dealerGroup:id,name', 'users' => fn ($q) => $q->select('id', 'account_id')->orderBy('created_at')];

        $dealers = Account::query()->where('type', CustomerType::Dealer->value)->where($hasRule)
            ->with($with)->orderBy('title')
            ->paginate(Pagination::PER_PAGE)->withQueryString()
            ->through($row);

        return Inertia::render('panel/shop/shipping/dealers', [
            'dealers' => $dealers,
            'q' => $term,
            // Arama: kuralı olsun olmasın bütün bayiler (ünvan, kod, üye adı / e-postası).
            'results' => mb_strlen($term) >= 2
                ? Account::query()->where('type', CustomerType::Dealer->value)
                    ->where(fn (Builder $q) => $q->where('title', 'like', "%{$term}%")
                        ->orWhere('code', 'like', "%{$term}%")
                        ->orWhereHas('users', fn (Builder $u) => $u->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")))
                    ->with($with)->orderBy('title')->limit(self::SEARCH_LIMIT)->get()->map($row)->all()
                : [],
            'general' => ShippingTerms::general()->payer->label(),
            'shippingOptions' => ShippingPayer::options(),
        ]);
    }

    public function updateDealer(Request $request, Account $account, DealerService $dealers): RedirectResponse
    {
        abort_unless($account->isDealer(), 404);

        $dealers->setShippingTerms($account, $this->validated($request), $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __(':name bayisinin kargo kuralı kaydedildi.', ['name' => $account->title])]);
    }

    /**
     * @return array{shipping_payer?: ?string, free_shipping_threshold?: ?string}
     */
    private function validated(Request $request): array
    {
        $input = ShippingTerms::normalize($request->only(['shipping_payer', 'free_shipping_threshold']));

        /** @var array{shipping_payer?: ?string, free_shipping_threshold?: ?string} */
        return Validator::make($input, ShippingTerms::rules(), [], ShippingTerms::attributes())->validate();
    }
}
