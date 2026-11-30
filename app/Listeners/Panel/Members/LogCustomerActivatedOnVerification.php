<?php

declare(strict_types=1);

namespace App\Listeners\Panel\Members;

use App\Concerns\LogsActivity;
use App\Enums\UserStatus;
use App\Events\Panel\Members\CustomerActivatedOnVerificationEvent;

class LogCustomerActivatedOnVerification
{
    use LogsActivity;

    public function handle(CustomerActivatedOnVerificationEvent $event): void
    {
        $label = $event->user->name !== '' ? $event->user->name : $event->user->email;

        $this->logActivity(
            logName: 'panel.member',
            subject: $event->user,
            causer: $event->user,
            event: 'status_updated',
            message: __(':member_label e-postasını doğruladı; müşteri hesabı kendiliğinden aktif oldu.', ['member_label' => $label]),
            properties: [
                'user_id' => $event->user->id,
                'old_status' => UserStatus::Draft->value,
                'new_status' => UserStatus::Active->value,
            ],
        );
    }
}
