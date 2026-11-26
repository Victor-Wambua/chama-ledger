<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Channels\SmsChannel;
use App\Notifications\Channels\WhatsAppChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base for every message the app sends to a member. Subclasses only say what
 * the message is; this class decides how it travels. Channels come from
 * config('chama.channels'): "mail" (the log mailer by default), "sms" and
 * "whatsapp" (both log stubs until a gateway is bound).
 */
abstract class ChamaNotification extends Notification
{
    abstract public function subject(): string;

    /** @return list<string> */
    abstract public function lines(): array;

    /** @return list<string|class-string> */
    public function via(object $notifiable): array
    {
        $map = ['mail' => 'mail', 'sms' => SmsChannel::class, 'whatsapp' => WhatsAppChannel::class];

        return array_values(array_filter(array_map(fn (string $c) => $map[$c] ?? null, (array) config('chama.channels'))));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject())->greeting('Hello '.($notifiable->name ?? 'member').',');
        foreach ($this->lines() as $line) {
            $mail->line($line);
        }

        return $mail->salutation('Chama Ledger');
    }

    /** The same message as one short text, for SMS and WhatsApp. */
    public function text(): string
    {
        return $this->subject().'. '.implode(' ', $this->lines());
    }
}
