<?php

declare(strict_types=1);

namespace App\Events\Panel\Members;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Kendi kaydolan perakende müşteri (vitrin) e-postasını doğruladı ve hesabı
 * Kısıtlı'dan Aktif'e kendiliğinden geçti (MemberService::activateVerifiedCustomer).
 */
class CustomerActivatedOnVerificationEvent
{
    use Dispatchable;

    public function __construct(public readonly User $user) {}
}
