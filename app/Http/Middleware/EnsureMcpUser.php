<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/mcp hem yönetici hem bayi anahtarını kabul eder: yöneticinin anahtarı
 * EnsureApiUser, bayininki EnsureDealerApiUser kurallarından geçer. Araç seti
 * de anahtarın sahibine göre seçilir (McpController).
 */
class EnsureMcpUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $guard = $user instanceof User && ! $user->user_type->isAdmin() ? new EnsureDealerApiUser : new EnsureApiUser;

        return $guard->handle($request, $next);
    }
}
