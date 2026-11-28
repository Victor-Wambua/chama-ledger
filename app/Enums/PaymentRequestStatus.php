<?php

declare(strict_types=1);

namespace App\Enums;

/** Where a "pay by M-Pesa prompt" request stands. Only Posted has touched the ledger. */
enum PaymentRequestStatus: string
{
    /** The prompt was sent (or is being sent); the gateway has not given a final answer. */
    case Pending = 'pending';
    /** The gateway said succeeded and the contribution is in the ledger. */
    case Posted = 'posted';
    /** Declined, cancelled, no answer in time, or never sent. Nothing was posted. */
    case Failed = 'failed';
    /** The gateway is holding it (late success, or its checks disagree). Nothing was posted. */
    case Review = 'review';
    /** A person looked at a review item and set it aside. Nothing was posted. */
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for M-Pesa',
            self::Posted => 'Posted to the books',
            self::Failed => 'Did not go through',
            self::Review => 'Needs a person',
            self::Dismissed => 'Set aside',
        };
    }
}
