<?php

declare(strict_types=1);

namespace App\Listeners\Account;

use App\Models\User;
use App\Services\Account\AccountProvisioner;
use App\Services\Panel\Members\MemberService;
use Illuminate\Auth\Events\Verified;

/**
 * E-postasını doğrulayan perakende müşteri (vitrin) kısıtlı kalmaz, aktif olur;
 * bayi hesabı yöneticinin onayını bekler. Hesap henüz açılmadıysa önce açılır
 * (ProvisionAccountOnEmailVerified ile sırası önemli olmasın diye; işlem tekrarlanabilir).
 */
class ActivateCustomerOnEmailVerified
{
    public function __construct(
        private readonly AccountProvisioner $provisioner,
        private readonly MemberService $members,
    ) {}

    public function handle(Verified $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $this->provisioner->ensureForUser($event->user);
        $this->members->activateVerifiedCustomer($event->user->refresh());
    }
}
