<?php

declare(strict_types=1);

namespace App\Http\Controllers\App\Account;

use App\Http\Controllers\Controller;
use App\Models\PersonalAccessToken;
use App\Services\Panel\Settings\ApiTokens\ApiTokenService;
use App\Services\Shop\ShopSettings;
use App\Support\Api\DealerApiAbilities;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Hesabım → Yapay Zekâ Asistanı: bayi kendi API / MCP anahtarını açar ve iptal
 * eder. Yalnız panelde bayi erişimi açıkken (Ayarlar → API Anahtarları) görünür.
 * Anahtar yalnız bu kullanıcının hesabını görür; sipariş vermez.
 */
class AssistantController extends Controller
{
    public function index(Request $request, ApiTokenService $tokens): Response
    {
        abort_unless(ShopSettings::bool('dealer_api_enabled'), 404);
        $labels = DealerApiAbilities::all();

        return Inertia::render('app/account/assistant', [
            'tokens' => $tokens->ownedBy($request->user())->map(fn (PersonalAccessToken $t): array => [
                'id' => $t->id,
                'name' => $t->name,
                'abilities' => array_values(array_map(fn (string $a): string => (string) ($labels[$a] ?? $a), (array) $t->abilities)),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'expires_at' => $t->expires_at?->toIso8601String(),
                'created_at' => $t->created_at?->toIso8601String(),
            ])->values()->all(),
            'abilities' => DealerApiAbilities::options(),
            'plainToken' => $request->session()->get('dealer_api_token'),
            'mcpUrl' => route('mcp'),
        ]);
    }

    public function store(Request $request, ApiTokenService $tokens): RedirectResponse
    {
        abort_unless(ShopSettings::bool('dealer_api_enabled'), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => [Rule::in(DealerApiAbilities::keys())],
        ], [], ['name' => __('ad'), 'abilities' => __('yetkiler')]);

        ['plain' => $plain] = $tokens->createForDealer($request->user(), $data['name'], $data['abilities']);

        return to_route('app.account.assistant.index')
            ->with('dealer_api_token', $plain)
            ->with('toast', ['type' => 'success', 'message' => __('Asistan anahtarı oluşturuldu. Anahtarı şimdi kopyalayın; bir daha gösterilmez.')]);
    }

    public function destroy(Request $request, string $token, ApiTokenService $tokens): RedirectResponse
    {
        // Yalnız kendi anahtarı: başka kullanıcının anahtarı 404.
        $model = $tokens->ownedBy($request->user())->firstWhere('id', $token);
        abort_if($model === null, 404);

        $tokens->revoke($model, $request->user());

        return to_route('app.account.assistant.index')
            ->with('toast', ['type' => 'success', 'message' => __(':name anahtarı iptal edildi.', ['name' => $model->name])]);
    }
}
