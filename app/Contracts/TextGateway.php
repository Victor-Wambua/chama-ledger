<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A way to deliver a short text message to a phone number: SMS today, WhatsApp
 * tomorrow. The only implementations in this repo are log stubs, so nothing is
 * ever sent to a real phone. A real gateway (for example Africa's Talking for
 * SMS, or the WhatsApp Business API) implements this one method and is bound
 * in AppServiceProvider.
 */
interface TextGateway
{
    /** @param string $to canonical number, e.g. +254700000001 */
    public function send(string $to, string $text): void;
}
