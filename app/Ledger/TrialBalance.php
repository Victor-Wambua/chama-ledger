<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Enums\AccountType;
use App\Support\Money;

final readonly class TrialBalance
{
    /** @param list<array{code: string, name: string, type: AccountType, debit: Money, credit: Money}> $rows */
    public function __construct(public array $rows) {}

    public function totalDebits(): Money
    {
        return array_reduce($this->rows, fn (Money $c, array $r) => $c->add($r['debit']), Money::zero());
    }

    public function totalCredits(): Money
    {
        return array_reduce($this->rows, fn (Money $c, array $r) => $c->add($r['credit']), Money::zero());
    }

    /** Always true for a healthy ledger. If it is ever false, stop and investigate. */
    public function isBalanced(): bool
    {
        return $this->totalDebits()->equals($this->totalCredits());
    }
}
