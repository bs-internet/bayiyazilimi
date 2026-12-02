<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify'ın sınırlayıcısı olmayan hesap güvenliği uçları: şifre onayı ve iki adımlı
 * doğrulama yönetimi. Ele geçirilmiş bir oturumla mevcut şifre ya da doğrulama kodu
 * tahmin edilmesin diye kullanıcı + IP başına dakikada 6 deneme.
 */
class ThrottleAccountSecurity
{
    public const MAX_ATTEMPTS = 6;

    public const ROUTES = [
        'password.confirm.store',
        'two-factor.confirm',
        'two-factor.enable',
        'two-factor.disable',
        'two-factor.regenerate-recovery-codes',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $request->routeIs(...self::ROUTES)) {
            return $next($request);
        }

        $key = 'account-security:'.($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw new ThrottleRequestsException(__('Çok fazla deneme yapıldı. Lütfen :seconds saniye sonra tekrar deneyin.', ['seconds' => RateLimiter::availableIn($key)]));
        }

        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
