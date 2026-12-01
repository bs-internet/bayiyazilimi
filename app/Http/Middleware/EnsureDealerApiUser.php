<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Shop\ShopSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bayi API'si (/api/v1/me) ve bayi MCP'si: anahtarın sahibi hesabı olan, giriş
 * yapabilen bir üye olmalı ve bayi erişimi panelde açık olmalı (Ayarlar → API
 * Anahtarları). Kısıtlı (taslak) üyenin anahtarı yalnız okur.
 */
class EnsureDealerApiUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->user_type->isAdmin() || ! $user->status->canLogin() || $user->account_id === null) {
            return response()->json(['message' => __('API anahtarı geçersiz: anahtarın sahibi etkin bir bayi kullanıcısı değil.')], 401);
        }

        if (! ShopSettings::bool('dealer_api_enabled')) {
            return response()->json(['message' => __('Bayi API ve asistan erişimi kapalı.')], 403);
        }

        if ($user->status->isReadOnly() && ! $request->isMethodSafe()) {
            return response()->json(['message' => __('Kısıtlı kullanıcının API anahtarı yalnız okuma yapabilir.')], 403);
        }

        return $next($request);
    }
}
