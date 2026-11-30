<?php

declare(strict_types=1);

use App\Enums\Shop\CustomerType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Activity;
use App\Models\User;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Features;

/**
 * Kendi kaydolan üye kısıtlı başlar. Perakende müşteri (vitrin hesabı) e-postasını
 * doğrulayınca aktif olur; bayi hesabı yöneticinin onayını bekler.
 */
beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::emailVerification());

    $this->verify = function (User $user) {
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);

        return $this->actingAs($user)->get($url);
    };

    $this->register = fn () => User::factory()->unverified()->create([
        'user_type' => UserType::Member,
        'status' => UserStatus::Draft,
        'account_id' => null,
    ]);
});

it('activates a self-registered retail customer when the e-mail is verified', function () {
    hooks()->filter('shop.default_account_type', fn () => CustomerType::Customer, 1000);
    $user = ($this->register)();

    ($this->verify)($user);

    $user->refresh();
    expect($user->status)->toBe(UserStatus::Active)
        ->and($user->account->type)->toBe(CustomerType::Customer)
        ->and(Activity::query()->where('subject_id', $user->id)->where('event', 'status_updated')->exists())->toBeTrue();
});

it('keeps a self-registered dealer restricted until an admin approves', function () {
    // Vitrin kuruluyken varsayılan hesap türü müşteridir; bayi (çekirdek varsayılanı) zorlanır.
    hooks()->filter('shop.default_account_type', fn () => CustomerType::Dealer, 1000);
    $user = ($this->register)();

    ($this->verify)($user);

    $user->refresh();
    expect($user->status)->toBe(UserStatus::Draft)
        ->and($user->account->type)->toBe(CustomerType::Dealer);
});

it('does not reopen a customer an admin made passive', function () {
    hooks()->filter('shop.default_account_type', fn () => CustomerType::Customer, 1000);
    $user = ($this->register)();
    $user->forceFill(['status' => UserStatus::Passive])->save();

    ($this->verify)($user);

    expect($user->fresh()->status)->toBe(UserStatus::Passive);
});
