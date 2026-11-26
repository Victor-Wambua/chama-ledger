<?php

declare(strict_types=1);

namespace App\Loans;

use App\Support\Money;

final readonly class AllocationPart
{
    public function __construct(
        public int $installmentId,
        public Money $penalty,
        public Money $interest,
        public Money $principal,
    ) {}
}
