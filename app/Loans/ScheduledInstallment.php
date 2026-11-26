<?php

declare(strict_types=1);

namespace App\Loans;

use App\Support\Money;
use Carbon\CarbonImmutable;

final readonly class ScheduledInstallment
{
    public function __construct(
        public int $number,
        public CarbonImmutable $dueOn,
        public Money $principal,
        public Money $interest,
    ) {}

    public function total(): Money
    {
        return $this->principal->add($this->interest);
    }
}
