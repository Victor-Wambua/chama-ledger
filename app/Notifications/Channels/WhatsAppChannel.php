<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Contracts\TextGateway;
use App\Notifications\ChamaNotification;

/** Notification channel "whatsapp". Off by default; add "whatsapp" to CHAMA_CHANNELS to enable the stub. */
final class WhatsAppChannel
{
    public function send(object $notifiable, ChamaNotification $notification): void
    {
        $to = $notifiable->routeNotificationFor('whatsapp', $notification);
        if (! is_string($to) || $to === '') {
            return;
        }

        app(TextGateway::class.'.whatsapp')->send($to, $notification->text());
    }
}
