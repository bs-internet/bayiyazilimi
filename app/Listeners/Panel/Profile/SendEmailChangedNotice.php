<?php

declare(strict_types=1);

namespace App\Listeners\Panel\Profile;

use App\Events\Panel\Profile\ProfileUpdatedEvent;
use App\Notifications\Auth\EmailChangedNotification;
use Illuminate\Support\Facades\Notification;

/**
 * E-posta değişince eski adrese uyarı gönderir (değişikliği hesap sahibi yapmadıysa haberi olsun).
 */
class SendEmailChangedNotice
{
    public function handle(ProfileUpdatedEvent $event): void
    {
        if (! $event->emailChanged || $event->previousEmail === null || $event->previousEmail === '') {
            return;
        }

        $user = $event->updatedBy;

        Notification::route('mail', $event->previousEmail)
            ->notify(new EmailChangedNotification($event->previousEmail, (string) $user->name, (string) $user->email));
    }
}
