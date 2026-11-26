<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Member;
use Illuminate\Support\Facades\Notification;

/** Single place to send, so tests, demo seeding and a "mute" switch all work the same way. */
final class Notifier
{
    public function send(Member $member, ChamaNotification $notification): void
    {
        if (! config('chama.notify')) {
            return;
        }

        Notification::send($member, $notification);
    }
}
