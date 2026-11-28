<?php

declare(strict_types=1);

namespace App\Mpesa\Gateway;

use RuntimeException;

/** The gateway could not be reached, or refused a request. The message is safe to show to a treasurer. */
final class GatewayException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const UNREACHABLE = 'unreachable';

    public const RATE_LIMITED = 'rate_limited';

    public const OVER_CAP = 'over_cap';

    public const REJECTED = 'rejected';

    public const REFERENCE_PENDING = 'reference_pending';

    public const UNAUTHORIZED = 'unauthorized';

    public const NOT_FOUND = 'not_found';

    public const SERVER = 'server';

    public function __construct(public readonly string $kind, string $message, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }

    /**
     * True when the gateway certainly did not create a payment, so nothing can arrive later.
     * An unreachable gateway or a server error might have created one before the answer was lost.
     */
    public function nothingWasCreated(): bool
    {
        return in_array($this->kind, [self::NOT_CONFIGURED, self::RATE_LIMITED, self::OVER_CAP, self::REJECTED, self::UNAUTHORIZED], true);
    }
}
