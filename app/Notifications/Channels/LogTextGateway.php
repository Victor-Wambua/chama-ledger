<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Contracts\TextGateway;
use Illuminate\Support\Facades\Log;

/** STUB. Writes the message to the application log instead of sending it. */
final class LogTextGateway implements TextGateway
{
    public function __construct(private readonly string $label) {}

    public function send(string $to, string $text): void
    {
        Log::info("[{$this->label} STUB, not sent] to {$to}: {$text}");
    }
}
