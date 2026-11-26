<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Support\Money;
use Carbon\CarbonImmutable;

final readonly class StatementRow
{
    public function __construct(
        public int $line,
        public string $receipt,
        public CarbonImmutable $paidAt,
        public Money $amount,
        public ?string $phone,
        public ?string $accountRef,
        public ?string $payerName,
    ) {}
}
