<?php

declare(strict_types=1);

namespace App\Notifications\Auth;

use App\Mail\Auth\EmailChangedMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * E-posta değişikliği uyarısı; eski adrese (Notification::route) gönderilir.
 */
class EmailChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $previousEmail,
        public readonly string $name,
        public readonly string $newEmail,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): EmailChangedMail
    {
        return (new EmailChangedMail($this->name, $this->newEmail))
            ->to($this->previousEmail);
    }
}
