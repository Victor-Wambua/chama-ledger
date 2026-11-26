<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Contracts\TextGateway;
use App\Notifications\ChamaNotification;

/** Notification channel "sms". Delivery is whatever TextGateway is bound as 'chama.sms' (a log stub by default). */
final class SmsChannel
{
    public function send(object $notifiable, ChamaNotification $notification): void
    {
        $to = $notifiable->routeNotificationFor('sms', $notification);
        if (! is_string($to) || $to === '') {
            return;
        }

        app(TextGateway::class.'.sms')->send($to, $notification->text());
    }
}
