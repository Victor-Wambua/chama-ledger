<?php

declare(strict_types=1);

namespace App\Loans;

use App\Support\Money;

final readonly class Allocation
{
    /** @param list<AllocationPart> $parts */
    public function __construct(public array $parts, public Money $unallocated) {}

    public function penalty(): Money
    {
        return array_reduce($this->parts, fn (Money $c, AllocationPart $p) => $c->add($p->penalty), Money::zero());
    }

    public function interest(): Money
    {
        return array_reduce($this->parts, fn (Money $c, AllocationPart $p) => $c->add($p->interest), Money::zero());
    }

    public function principal(): Money
    {
        return array_reduce($this->parts, fn (Money $c, AllocationPart $p) => $c->add($p->principal), Money::zero());
    }

    public function total(): Money
    {
        return $this->penalty()->add($this->interest())->add($this->principal());
    }
}
