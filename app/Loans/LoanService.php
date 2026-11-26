<?php

declare(strict_types=1);

namespace App\Loans;

use App\Enums\AccountCode;
use App\Enums\LoanStatus;
use App\Enums\Role;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Loan;
use App\Models\LoanApproval;
use App\Models\LoanInstallment;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class LoanService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly LoanScheduleCalculator $calculator,
        private readonly RepaymentAllocator $allocator,
    ) {}

    /** The most this member could borrow today: limit multiple x savings, less loans already out. */
    public function availableToBorrow(Chama $chama, Member $member): Money
    {
        $savings = $this->ledger->balance($chama, AccountCode::MemberSavings, $member->id);
        $limit = $savings->times((int) $chama->loan_limit_multiple);

        $committed = Loan::query()->with('installments')
            ->where('member_id', $member->id)
            ->whereIn('status', [LoanStatus::Applied, LoanStatus::Approved, LoanStatus::Active, LoanStatus::Defaulted])
            ->get()
            ->reduce(fn (Money $c, Loan $l) => $c->add(
                $l->status->isOutstanding() ? $l->outstandingPrincipal() : $l->principal()
            ), Money::zero());

        return $limit->sub($committed)->max(Money::zero());
    }

    public function apply(Chama $chama, Member $member, Money $principal, int $termMonths, ?string $purpose, CarbonInterface $on): Loan
    {
        if (! $member->active) {
            throw new LoanRuleViolation('Only active members can borrow.');
        }
        if (! $principal->isPositive()) {
            throw new LoanRuleViolation('The loan amount must be more than zero.');
        }
        if ($termMonths < 1 || $termMonths > (int) $chama->loan_max_term_months) {
            throw new LoanRuleViolation("The repayment period must be between 1 and {$chama->loan_max_term_months} months.");
        }
        if (Loan::query()->where('member_id', $member->id)->where('status', LoanStatus::Defaulted->value)->exists()) {
            throw new LoanRuleViolation('A member with a loan in default cannot borrow again.');
        }

        $available = $this->availableToBorrow($chama, $member);
        if ($principal->greaterThan($available)) {
            throw new LoanRuleViolation("You can borrow up to {$available} ({$chama->loan_limit_multiple}x your savings, less what you already owe).");
        }

        return Loan::query()->create([
            'chama_id' => $chama->id,
            'member_id' => $member->id,
            'principal_cents' => $principal->cents,
            'method' => $chama->loan_method,
            'interest_bps' => $chama->loan_interest_bps,
            'term_months' => $termMonths,
            'purpose' => $purpose,
            'status' => LoanStatus::Applied,
            'applied_on' => $on->toDateString(),
        ]);
    }

    /**
     * Record an official's vote. This is where the two-person rule lives:
     *  - only officials vote, and never on their own loan;
     *  - one vote each;
     *  - the loan is approved only when enough distinct officials have approved;
     *  - any official's rejection ends the application.
     */
    public function decide(Loan $loan, Member $official, bool $approve, ?string $comment = null): Loan
    {
        return DB::transaction(function () use ($loan, $official, $approve, $comment): Loan {
            $loan = Loan::query()->lockForUpdate()->findOrFail($loan->id);

            if ($official->chama_id !== $loan->chama_id || ! $official->active || ! $official->isOfficial()) {
                throw new LoanRuleViolation('Only an official of this chama can decide on a loan.');
            }
            if ($official->id === $loan->member_id) {
                throw new LoanRuleViolation('You cannot decide on your own loan.');
            }
            if ($loan->status !== LoanStatus::Applied) {
                throw new LoanRuleViolation('This loan is no longer awaiting a decision.');
            }
            if (LoanApproval::query()->where('loan_id', $loan->id)->where('member_id', $official->id)->exists()) {
                throw new LoanRuleViolation('You have already recorded your decision on this loan.');
            }

            LoanApproval::query()->create([
                'loan_id' => $loan->id,
                'member_id' => $official->id,
                'decision' => $approve ? 'approve' : 'reject',
                'comment' => $comment,
            ]);

            if (! $approve) {
                $loan->update(['status' => LoanStatus::Rejected]);
            } elseif ($this->approvalCount($loan) >= (int) Chama::query()->findOrFail($loan->chama_id)->approvals_required) {
                $loan->update(['status' => LoanStatus::Approved]);
            }

            return $loan;
        });
    }

    public function approvalCount(Loan $loan): int
    {
        return LoanApproval::query()->where('loan_id', $loan->id)->where('decision', 'approve')->count();
    }

    /** Pay out an approved loan and fix its repayment schedule. Treasurer only. */
    public function disburse(Loan $loan, Member $treasurer, CarbonInterface $on, ?User $by = null): Loan
    {
        return DB::transaction(function () use ($loan, $treasurer, $on, $by): Loan {
            $loan = Loan::query()->lockForUpdate()->findOrFail($loan->id);
            $chama = Chama::query()->findOrFail($loan->chama_id);

            if ($treasurer->chama_id !== $loan->chama_id || $treasurer->role !== Role::Treasurer) {
                throw new LoanRuleViolation('Only the treasurer can pay out a loan.');
            }
            if ($treasurer->id === $loan->member_id) {
                throw new LoanRuleViolation('The treasurer cannot pay out their own loan.');
            }
            if ($loan->status !== LoanStatus::Approved) {
                throw new LoanRuleViolation('Only an approved loan can be paid out.');
            }
            if ($this->ledger->balance($chama, AccountCode::Cash)->lessThan($loan->principal())) {
                throw new LoanRuleViolation('The group does not have enough cash to pay out this loan.');
            }

            $member = Member::query()->findOrFail($loan->member_id);
            $entry = $this->ledger->post($chama, $on, "Loan paid out to {$member->name}", [
                Line::debit(AccountCode::LoansReceivable, $loan->principal(), $member),
                Line::credit(AccountCode::Cash, $loan->principal()),
            ], $loan, $by);

            foreach ($this->calculator->generate($loan->principal(), $loan->method, (int) $loan->interest_bps, (int) $loan->term_months, $on) as $row) {
                LoanInstallment::query()->create([
                    'loan_id' => $loan->id,
                    'number' => $row->number,
                    'due_on' => $row->dueOn->toDateString(),
                    'principal_cents' => $row->principal->cents,
                    'interest_cents' => $row->interest->cents,
                ]);
            }

            $loan->update([
                'status' => LoanStatus::Active,
                'disbursed_on' => $on->toDateString(),
                'disbursed_by' => $treasurer->id,
                'disbursement_entry_id' => $entry->id,
            ]);

            return $loan->load('installments');
        });
    }

    /**
     * Take a repayment. The amount is split penalty -> interest -> principal,
     * oldest instalment first, and posted as one balanced entry.
     */
    public function repay(Loan $loan, Money $amount, CarbonInterface $on, string $method = 'mpesa', ?string $reference = null, ?User $by = null): LoanRepayment
    {
        return DB::transaction(fn (): LoanRepayment => $this->applyPayment($loan, $amount, $on, $method, $reference, $by, false));
    }

    /**
     * What it costs to close the loan today: all principal and penalties, plus
     * interest on every instalment already due and on the one in progress.
     * Interest for later months is waived.
     */
    public function settlementQuote(Loan $loan, CarbonInterface $on): Money
    {
        $loan->loadMissing('installments');
        $day = CarbonImmutable::instance($on)->startOfDay();
        $total = Money::zero();
        $currentSeen = false;

        foreach ($loan->installments as $i) {
            $total = $total->add($i->penaltyDue())->add($i->principalDue());
            $countsInterest = $i->due_on->lessThanOrEqualTo($day) || ! $currentSeen;
            if ($countsInterest) {
                $total = $total->add($i->interestDue());
            }
            if ($i->due_on->greaterThan($day)) {
                $currentSeen = true;
            }
        }

        return $total;
    }

    /** Pay the settlement quote and close the loan; interest for later months is written off the schedule. */
    public function settle(Loan $loan, CarbonInterface $on, string $method = 'mpesa', ?string $reference = null, ?User $by = null): LoanRepayment
    {
        return DB::transaction(function () use ($loan, $on, $method, $reference, $by): LoanRepayment {
            $loan = Loan::query()->lockForUpdate()->with('installments')->findOrFail($loan->id);
            if (! $loan->status->isOutstanding()) {
                throw new LoanRuleViolation('This loan is not open.');
            }

            $quote = $this->settlementQuote($loan, $on);
            $day = CarbonImmutable::instance($on)->startOfDay();

            // Waive the interest the quote leaves out, so the schedule can reach zero.
            $currentSeen = false;
            foreach ($loan->installments as $i) {
                $counts = $i->due_on->lessThanOrEqualTo($day) || ! $currentSeen;
                if (! $counts) {
                    $i->update(['interest_cents' => $i->interest_paid_cents]);
                }
                if ($i->due_on->greaterThan($day)) {
                    $currentSeen = true;
                }
            }
            $loan->unsetRelation('installments');

            return $this->applyPayment($loan, $quote, $on, $method, $reference, $by, true);
        });
    }

    /**
     * Add a one-off penalty to every instalment that is past due and unpaid.
     * Idempotent: each instalment is penalised at most once.
     *
     * @return int instalments penalised
     */
    public function applyOverduePenalties(Chama $chama, CarbonInterface $today): int
    {
        $today = CarbonImmutable::instance($today)->startOfDay();
        $count = 0;

        $installments = LoanInstallment::query()
            ->whereHas('loan', fn ($q) => $q->where('chama_id', $chama->id)->whereIn('status', [LoanStatus::Active->value, LoanStatus::Defaulted->value]))
            ->where('due_on', '<', $today->toDateString())
            ->whereNull('penalty_applied_on')
            ->get();

        foreach ($installments as $i) {
            $unpaid = $i->principalDue()->add($i->interestDue());
            if ($unpaid->isZero()) {
                continue;
            }
            $i->update([
                'penalty_cents' => $unpaid->bps((int) $chama->loan_penalty_bps)->cents,
                'penalty_applied_on' => $today->toDateString(),
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Flag loans whose oldest unpaid instalment is more than the chama's
     * default threshold overdue. Returns the loans newly flagged.
     *
     * @return list<Loan>
     */
    public function flagDefaults(Chama $chama, CarbonInterface $today): array
    {
        $today = CarbonImmutable::instance($today)->startOfDay();
        $threshold = $today->subDays((int) $chama->loan_default_after_days);
        $flagged = [];

        $loans = Loan::query()->with('installments')->where('chama_id', $chama->id)->where('status', LoanStatus::Active->value)->get();
        foreach ($loans as $loan) {
            $oldest = $loan->installments->first(fn (LoanInstallment $i) => ! $i->isCleared());
            if ($oldest !== null && $oldest->due_on->lessThan($threshold)) {
                $loan->update(['status' => LoanStatus::Defaulted, 'defaulted_on' => $today->toDateString()]);
                $flagged[] = $loan;
            }
        }

        return $flagged;
    }

    /** Amount that is past its due date and unpaid. */
    public function arrears(Loan $loan, CarbonInterface $today): Money
    {
        $loan->loadMissing('installments');
        $day = CarbonImmutable::instance($today)->startOfDay();

        return $loan->installments
            ->filter(fn (LoanInstallment $i) => $i->due_on->lessThan($day))
            ->reduce(fn (Money $c, LoanInstallment $i) => $c->add($i->outstanding()), Money::zero());
    }

    public function daysOverdue(Loan $loan, CarbonInterface $today): int
    {
        $loan->loadMissing('installments');
        $oldest = $loan->installments->first(fn (LoanInstallment $i) => ! $i->isCleared());
        $day = CarbonImmutable::instance($today)->startOfDay();

        return $oldest !== null && $oldest->due_on->lessThan($day) ? (int) $oldest->due_on->diffInDays($day) : 0;
    }

    private function applyPayment(Loan $loan, Money $amount, CarbonInterface $on, string $method, ?string $reference, ?User $by, bool $isSettlement): LoanRepayment
    {
        $loan = Loan::query()->lockForUpdate()->findOrFail($loan->id);
        $loan->load('installments');

        if (! $loan->status->isOutstanding()) {
            throw new LoanRuleViolation('This loan is not open for repayment.');
        }
        if (! $amount->isPositive()) {
            throw new LoanRuleViolation('The repayment must be more than zero.');
        }
        if ($amount->greaterThan($loan->outstandingTotal())) {
            throw new LoanRuleViolation("That is more than is owed ({$loan->outstandingTotal()}).");
        }

        $chama = Chama::query()->findOrFail($loan->chama_id);
        $member = Member::query()->findOrFail($loan->member_id);
        $allocation = $this->allocator->allocate($loan->installments, $amount);

        $lines = [Line::debit(AccountCode::Cash, $amount, null, "Repayment from {$member->name}")];
        if ($allocation->principal()->isPositive()) {
            $lines[] = Line::credit(AccountCode::LoansReceivable, $allocation->principal(), $member);
        }
        if ($allocation->interest()->isPositive()) {
            $lines[] = Line::credit(AccountCode::InterestIncome, $allocation->interest());
        }
        if ($allocation->penalty()->isPositive()) {
            $lines[] = Line::credit(AccountCode::FineIncome, $allocation->penalty(), null, 'Loan late penalty');
        }

        $entry = $this->ledger->post($chama, $on, ($isSettlement ? 'Loan settled by ' : 'Loan repayment from ').$member->name, $lines, $loan, $by);

        foreach ($allocation->parts as $part) {
            $installment = $loan->installments->firstWhere('id', $part->installmentId);
            $installment?->update([
                'penalty_paid_cents' => $installment->penalty_paid_cents + $part->penalty->cents,
                'interest_paid_cents' => $installment->interest_paid_cents + $part->interest->cents,
                'principal_paid_cents' => $installment->principal_paid_cents + $part->principal->cents,
            ]);
        }

        $repayment = LoanRepayment::query()->create([
            'loan_id' => $loan->id,
            'amount_cents' => $amount->cents,
            'penalty_cents' => $allocation->penalty()->cents,
            'interest_cents' => $allocation->interest()->cents,
            'principal_cents' => $allocation->principal()->cents,
            'paid_on' => $on->toDateString(),
            'method' => $method,
            'reference' => $reference,
            'is_settlement' => $isSettlement,
            'journal_entry_id' => $entry->id,
            'recorded_by' => $by?->id,
        ]);

        $loan->load('installments');
        if ($loan->outstandingTotal()->isZero()) {
            $loan->update(['status' => LoanStatus::Settled, 'settled_on' => $on->toDateString()]);
        } elseif ($loan->status === LoanStatus::Defaulted && $this->daysOverdue($loan, $on) <= (int) $chama->loan_default_after_days) {
            $loan->update(['status' => LoanStatus::Active, 'defaulted_on' => null]);
        }

        return $repayment;
    }
}
