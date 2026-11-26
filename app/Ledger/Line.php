<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Enums\AccountCode;
use App\Models\Member;
use App\Support\Money;

/** One side of a posting, before it is written. */
final readonly class Line
{
    private function __construct(
        public AccountCode $account,
        public Money $debit,
        public Money $credit,
        public ?int $memberId,
        public ?string $memo,
    ) {}

    public static function debit(AccountCode $account, Money $amount, Member|int|null $member = null, ?string $memo = null): self
    {
        return new self($account, $amount, Money::zero(), self::id($member), $memo);
    }

    public static function credit(AccountCode $account, Money $amount, Member|int|null $member = null, ?string $memo = null): self
    {
        return new self($account, Money::zero(), $amount, self::id($member), $memo);
    }

    public function swapped(): self
    {
        return new self($this->account, $this->credit, $this->debit, $this->memberId, $this->memo);
    }

    private static function id(Member|int|null $member): ?int
    {
        return $member instanceof Member ? (int) $member->id : $member;
    }
}
