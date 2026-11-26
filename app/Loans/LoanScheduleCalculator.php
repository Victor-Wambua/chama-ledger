<?php

declare(strict_types=1);

namespace App\Loans;

use App\Enums\LoanMethod;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Pure maths: turns a loan's terms into a month-by-month repayment schedule.
 *
 * Rounding rules (all in integer cents, so no cent is ever created or lost):
 *  - Interest is rounded half-up, once per calculation step.
 *  - Principal is never rounded: it is divided with Money::split(), and the
 *    last instalment absorbs whatever the earlier ones could not.
 *  - Therefore sum(principal) is always exactly the amount lent.
 */
final class LoanScheduleCalculator
{
    /**
     * @param  int  $monthlyBps  interest per month in basis points (1 000 = 10%)
     * @return list<ScheduledInstallment>
     */
    public function generate(Money $principal, LoanMethod $method, int $monthlyBps, int $months, CarbonInterface $disbursedOn): array
    {
        if (! $principal->isPositive()) {
            throw new InvalidArgumentException('Loan principal must be positive.');
        }
        if ($months < 1) {
            throw new InvalidArgumentException('A loan needs at least one instalment.');
        }
        if ($monthlyBps < 0) {
            throw new InvalidArgumentException('Interest rate cannot be negative.');
        }

        $base = CarbonImmutable::instance($disbursedOn)->startOfDay();

        return match ($method) {
            LoanMethod::Flat => $this->flat($principal, $monthlyBps, $months, $base),
            LoanMethod::Reducing => $this->reducing($principal, $monthlyBps, $months, $base),
        };
    }

    /**
     * Flat: interest is charged on the original amount for every month.
     * Total interest = principal x rate x months, rounded once, then spread
     * evenly with the last instalment taking the remainder.
     *
     * @return list<ScheduledInstallment>
     */
    private function flat(Money $principal, int $bps, int $months, CarbonImmutable $base): array
    {
        $totalInterest = Money::cents(Money::roundedDivide($principal->cents * $bps * $months, 10_000));
        $principals = $principal->split($months);
        $interests = $totalInterest->split($months);

        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $out[] = new ScheduledInstallment($i + 1, $base->addMonthsNoOverflow($i + 1), $principals[$i], $interests[$i]);
        }

        return $out;
    }

    /**
     * Reducing balance: equal monthly instalments (EMI); interest each month is
     * charged on what is still owed. The EMI is rounded to the cent once; the
     * final instalment clears the exact remaining balance, so it differs from
     * the others by a few cents.
     *
     * @return list<ScheduledInstallment>
     */
    private function reducing(Money $principal, int $bps, int $months, CarbonImmutable $base): array
    {
        $balance = $principal;
        $emi = $this->emi($principal, $bps, $months);

        $out = [];
        for ($i = 1; $i <= $months; $i++) {
            $interest = $balance->bps($bps);
            $part = $i === $months ? $balance : Money::cents(min($emi->cents - $interest->cents, $balance->cents))->max(Money::zero());
            $out[] = new ScheduledInstallment($i, $base->addMonthsNoOverflow($i), $part, $interest);
            $balance = $balance->sub($part);
        }

        return $out;
    }

    /** Equal monthly instalment for a reducing-balance loan, rounded to the cent. */
    public function emi(Money $principal, int $monthlyBps, int $months): Money
    {
        if ($monthlyBps === 0) {
            return Money::cents(Money::roundedDivide($principal->cents, $months));
        }

        $r = $monthlyBps / 10_000;
        $emi = $principal->cents * $r / (1 - (1 + $r) ** -$months);

        return Money::cents((int) round($emi));
    }
}
