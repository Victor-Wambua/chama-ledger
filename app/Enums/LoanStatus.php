<?php

declare(strict_types=1);

namespace App\Enums;

enum LoanStatus: string
{
    case Applied = 'applied';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Active = 'active';
    case Settled = 'settled';
    case Defaulted = 'defaulted';

    public function label(): string
    {
        return match ($this) {
            self::Applied => 'Awaiting approval',
            self::Approved => 'Approved, not yet paid out',
            self::Rejected => 'Rejected',
            self::Active => 'Active',
            self::Settled => 'Settled',
            self::Defaulted => 'In default',
        };
    }

    /** Statuses in which money is owed to the group. */
    public function isOutstanding(): bool
    {
        return $this === self::Active || $this === self::Defaulted;
    }
}
