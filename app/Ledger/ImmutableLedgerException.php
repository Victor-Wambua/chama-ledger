<?php

declare(strict_types=1);

namespace App\Ledger;

final class ImmutableLedgerException extends LedgerException
{
    public static function forUpdate(): self
    {
        return new self('Ledger rows cannot be edited. Post a reversing entry instead.');
    }

    public static function forDelete(): self
    {
        return new self('Ledger rows cannot be deleted. Post a reversing entry instead.');
    }
}
