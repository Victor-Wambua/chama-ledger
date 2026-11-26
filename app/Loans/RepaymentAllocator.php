<?php

declare(strict_types=1);

namespace App\Loans;

use App\Models\LoanInstallment;
use App\Support\Money;

/**
 * Decides where a repayment goes. Oldest instalment first; within an
 * instalment: penalty, then interest, then principal. A payment that is larger
 * than the oldest instalment spills into the next one.
 */
final class RepaymentAllocator
{
    /**
     * @param  iterable<LoanInstallment>  $installments  ordered by number
     */
    public function allocate(iterable $installments, Money $amount): Allocation
    {
        $remaining = $amount;
        $parts = [];

        foreach ($installments as $installment) {
            if ($remaining->isZero()) {
                break;
            }

            $penalty = $remaining->min($installment->penaltyDue());
            $remaining = $remaining->sub($penalty);
            $interest = $remaining->min($installment->interestDue());
            $remaining = $remaining->sub($interest);
            $principal = $remaining->min($installment->principalDue());
            $remaining = $remaining->sub($principal);

            if ($penalty->add($interest)->add($principal)->isPositive()) {
                $parts[] = new AllocationPart((int) $installment->id, $penalty, $interest, $principal);
            }
        }

        return new Allocation($parts, $remaining);
    }
}
