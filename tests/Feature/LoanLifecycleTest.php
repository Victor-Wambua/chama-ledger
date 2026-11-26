<?php

declare(strict_types=1);

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\LoanMethod;
use App\Enums\LoanStatus;
use App\Ledger\LedgerService;
use App\Loans\LoanRuleViolation;
use App\Loans\LoanService;
use App\Models\Loan;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->world = chamaWithOfficers(['loan_interest_bps' => 1_000, 'loan_method' => LoanMethod::Flat, 'loan_limit_multiple' => 3], 2);
    ['chama' => $this->chama, 'chair' => $this->chair, 'treasurer' => $this->treasurer, 'secretary' => $this->secretary, 'members' => [$this->ann, $this->bob]] = $this->world;
    $this->loans = app(LoanService::class);
    $this->ledger = app(LedgerService::class);
    $this->day = fn (string $d) => CarbonImmutable::parse($d);

    // Ann has saved KES 10,000; the group holds KES 60,000 of cash in total.
    app(ContributionService::class)->record($this->chama, $this->ann, Money::kes(10_000), ($this->day)('2026-01-05'), period: '2026-01');
    app(ContributionService::class)->record($this->chama, $this->bob, Money::kes(50_000), ($this->day)('2026-01-05'), period: '2026-01');

    $this->approvedLoan = function (int $shillings = 20_000, int $months = 4): Loan {
        $loan = $this->loans->apply($this->chama, $this->ann, Money::kes($shillings), $months, 'School fees', ($this->day)('2026-02-01'));
        $this->loans->decide($loan, $this->chair, true);
        $this->loans->decide($loan, $this->secretary, true);

        return $loan->refresh();
    };
});

it('limits borrowing to a multiple of savings, less what is already owed', function () {
    expect($this->loans->availableToBorrow($this->chama, $this->ann)->cents)->toBe(3_000_000)
        ->and(fn () => $this->loans->apply($this->chama, $this->ann, Money::kes(30_001), 3, null, now()))
        ->toThrow(LoanRuleViolation::class, 'You can borrow up to');

    ($this->approvedLoan)(20_000);
    expect($this->loans->availableToBorrow($this->chama, $this->ann)->cents)->toBe(1_000_000);
});

it('rejects bad applications', function () {
    expect(fn () => $this->loans->apply($this->chama, $this->ann, Money::zero(), 3, null, now()))->toThrow(LoanRuleViolation::class)
        ->and(fn () => $this->loans->apply($this->chama, $this->ann, Money::kes(1_000), 13, null, now()))->toThrow(LoanRuleViolation::class)
        ->and(fn () => $this->loans->apply($this->chama, $this->ann, Money::kes(1_000), 0, null, now()))->toThrow(LoanRuleViolation::class);

    $this->ann->update(['active' => false]);
    expect(fn () => $this->loans->apply($this->chama, $this->ann->fresh(), Money::kes(1_000), 3, null, now()))->toThrow(LoanRuleViolation::class, 'active');
});

it('needs two distinct officials: one approval is not enough', function () {
    $loan = $this->loans->apply($this->chama, $this->ann, Money::kes(20_000), 4, null, ($this->day)('2026-02-01'));

    $this->loans->decide($loan, $this->chair, true);
    expect($loan->fresh()->status)->toBe(LoanStatus::Applied);

    $this->loans->decide($loan, $this->secretary, true);
    expect($loan->fresh()->status)->toBe(LoanStatus::Approved);
});

it('does not let one official approve twice to make up the numbers', function () {
    $loan = $this->loans->apply($this->chama, $this->ann, Money::kes(20_000), 4, null, now());
    $this->loans->decide($loan, $this->chair, true);

    expect(fn () => $this->loans->decide($loan, $this->chair, true))->toThrow(LoanRuleViolation::class, 'already');
    expect($loan->fresh()->status)->toBe(LoanStatus::Applied);
});

it('blocks an official deciding on their own application, and still needs two other officials', function () {
    app(ContributionService::class)->record($this->chama, $this->treasurer, Money::kes(10_000), ($this->day)('2026-01-06'), period: '2026-01');
    $loan = $this->loans->apply($this->chama, $this->treasurer, Money::kes(5_000), 3, null, now());

    expect(fn () => $this->loans->decide($loan, $this->treasurer, true))->toThrow(LoanRuleViolation::class, 'own loan');

    // The borrower being an official does not lower the bar: two OTHER officials are still needed.
    $this->loans->decide($loan, $this->chair, true);
    expect($loan->fresh()->status)->toBe(LoanStatus::Applied);
    $this->loans->decide($loan, $this->secretary, true);
    expect($loan->fresh()->status)->toBe(LoanStatus::Approved);
});

it('only officials can decide', function () {
    $loan = $this->loans->apply($this->chama, $this->ann, Money::kes(5_000), 3, null, now());

    expect(fn () => $this->loans->decide($loan, $this->bob, true))->toThrow(LoanRuleViolation::class, 'official');
});

it('lets any official reject, which ends the application', function () {
    $loan = $this->loans->apply($this->chama, $this->ann, Money::kes(5_000), 3, null, now());
    $this->loans->decide($loan, $this->chair, false, 'Too many open loans');

    expect($loan->fresh()->status)->toBe(LoanStatus::Rejected)
        ->and(fn () => $this->loans->decide($loan, $this->secretary, true))->toThrow(LoanRuleViolation::class, 'no longer');
});

it('disburses only an approved loan, only by the treasurer, and builds the schedule', function () {
    $loan = $this->loans->apply($this->chama, $this->ann, Money::kes(10_000), 4, null, ($this->day)('2026-02-01'));

    expect(fn () => $this->loans->disburse($loan, $this->treasurer, now()))->toThrow(LoanRuleViolation::class, 'approved');

    $loan = ($this->approvedLoan)(20_000);
    expect(fn () => $this->loans->disburse($loan, $this->chair, now()))->toThrow(LoanRuleViolation::class, 'treasurer');

    $loan = $this->loans->disburse($loan, $this->treasurer, ($this->day)('2026-02-10'));

    expect($loan->status)->toBe(LoanStatus::Active)
        ->and($loan->installments)->toHaveCount(4)
        ->and($loan->installments->sum('principal_cents'))->toBe(2_000_000)
        ->and($loan->installments->sum('interest_cents'))->toBe(800_000)  // 20,000 x 10% x 4
        ->and($this->ledger->balance($this->chama, AccountCode::LoansReceivable, $this->ann->id)->cents)->toBe(2_000_000)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(4_000_000);
});

it('will not pay out more cash than the group holds', function () {
    app(ContributionService::class)->record($this->chama, $this->ann, Money::kes(100_000), ($this->day)('2026-01-06'), period: '2026-02');
    $this->ledger->post($this->chama, now(), 'Cash leaves', [
        App\Ledger\Line::debit(AccountCode::MemberSavings, Money::kes(150_000)), App\Ledger\Line::credit(AccountCode::Cash, Money::kes(150_000)),
    ]);
    $loan = ($this->approvedLoan)(20_000);

    expect(fn () => $this->loans->disburse($loan, $this->treasurer, now()))->toThrow(LoanRuleViolation::class, 'enough cash');
});

it('takes a repayment, splitting penalty, interest and principal into the right accounts', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(10_000, 2), $this->treasurer, ($this->day)('2026-02-10'));
    // Flat 10% x 2 months: interest 1,000 a month; principal 5,000 a month. Instalment = 6,000.
    $loan->installments->first()->update(['penalty_cents' => 30_000]);

    $r = $this->loans->repay($loan, Money::kes(4_000), ($this->day)('2026-03-12'));

    expect([$r->penalty_cents, $r->interest_cents, $r->principal_cents])->toBe([30_000, 100_000, 270_000])
        ->and($this->ledger->balance($this->chama, AccountCode::FineIncome)->cents)->toBe(30_000)
        ->and($this->ledger->balance($this->chama, AccountCode::InterestIncome)->cents)->toBe(100_000)
        ->and($this->ledger->balance($this->chama, AccountCode::LoansReceivable, $this->ann->id)->cents)->toBe(1_000_000 - 270_000)
        ->and($this->ledger->verify($this->chama))->toBe([]);
});

it('settles the loan when the last cent is paid, and the receivable falls to zero', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(10_000, 2), $this->treasurer, ($this->day)('2026-02-10'));

    $this->loans->repay($loan, Money::kes(6_000), ($this->day)('2026-03-10'));
    expect($loan->fresh()->status)->toBe(LoanStatus::Active);

    $this->loans->repay($loan, Money::kes(6_000), ($this->day)('2026-04-10'));

    expect($loan->fresh()->status)->toBe(LoanStatus::Settled)
        ->and($loan->fresh()->settled_on->toDateString())->toBe('2026-04-10')
        ->and($this->ledger->balance($this->chama, AccountCode::LoansReceivable)->cents)->toBe(0)
        ->and($this->ledger->balance($this->chama, AccountCode::InterestIncome)->cents)->toBe(200_000);
});

it('rejects repayments of zero, of more than is owed, and on loans that are not open', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(10_000, 2), $this->treasurer, ($this->day)('2026-02-10'));

    expect(fn () => $this->loans->repay($loan, Money::zero(), now()))->toThrow(LoanRuleViolation::class)
        ->and(fn () => $this->loans->repay($loan, Money::kes(12_001), now()))->toThrow(LoanRuleViolation::class, 'more than is owed');

    $this->loans->repay($loan, Money::kes(12_000), now());
    expect(fn () => $this->loans->repay($loan, Money::kes(1), now()))->toThrow(LoanRuleViolation::class, 'not open');
});

it('quotes early settlement: principal plus interest to date, with later interest waived', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(12_000, 4), $this->treasurer, ($this->day)('2026-02-10'));
    // Flat 10%: each instalment = principal 3,000 + interest 1,200. Due 10 Mar, 10 Apr, 10 May, 10 Jun.
    $this->loans->repay($loan, Money::kes(4_200), ($this->day)('2026-03-10'));

    // On 20 Apr: instalment 2 (due 10 Apr) is overdue, instalment 3 is "in progress".
    // Principal left 9,000 + interest for instalments 2 and 3 (2 x 1,200) = 11,400. Instalment 4's interest is waived.
    expect($this->loans->settlementQuote($loan->fresh(), ($this->day)('2026-04-20'))->cents)->toBe(1_140_000);

    $r = $this->loans->settle($loan, ($this->day)('2026-04-20'));

    expect($r->is_settlement)->toBeTrue()->and($r->amount_cents)->toBe(1_140_000)
        ->and($loan->fresh()->status)->toBe(LoanStatus::Settled)
        ->and($this->ledger->balance($this->chama, AccountCode::LoansReceivable)->cents)->toBe(0)
        // 1,200 already paid + 2,400 settled; the waived 1,200 is never booked.
        ->and($this->ledger->balance($this->chama, AccountCode::InterestIncome)->cents)->toBe(360_000);
});

it('adds a one-off penalty to overdue instalments, once', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(12_000, 4), $this->treasurer, ($this->day)('2026-02-10'));

    expect($this->loans->applyOverduePenalties($this->chama, ($this->day)('2026-03-11')))->toBe(1);
    // 5% of the 4,200 instalment = 210.00
    expect($loan->installments()->first()->penalty_cents)->toBe(21_000)
        ->and($this->loans->applyOverduePenalties($this->chama, ($this->day)('2026-03-12')))->toBe(0);
});

it('flags a loan as defaulted after the chama threshold, and returns it to active once the member catches up', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(12_000, 4), $this->treasurer, ($this->day)('2026-02-10'));

    expect($this->loans->flagDefaults($this->chama, ($this->day)('2026-05-01')))->toBe([]);  // 52 days overdue

    $flagged = $this->loans->flagDefaults($this->chama, ($this->day)('2026-06-15'));          // 97 days overdue
    expect($flagged)->toHaveCount(1)
        ->and($loan->fresh()->status)->toBe(LoanStatus::Defaulted)
        ->and(fn () => $this->loans->apply($this->chama, $this->ann, Money::kes(100), 1, null, now()))
        ->toThrow(LoanRuleViolation::class, 'default');

    // Pays the three instalments that fell due before 15 June (3 x 4,200): the loan is no longer in default.
    $this->loans->repay($loan, Money::kes(12_600), ($this->day)('2026-06-15'));
    expect($loan->fresh()->status)->toBe(LoanStatus::Active);
});

it('reports arrears and days overdue', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(12_000, 4), $this->treasurer, ($this->day)('2026-02-10'));

    expect($this->loans->arrears($loan, ($this->day)('2026-03-01'))->cents)->toBe(0)
        ->and($this->loans->arrears($loan->fresh(), ($this->day)('2026-04-11'))->cents)->toBe(840_000)
        ->and($this->loans->daysOverdue($loan->fresh(), ($this->day)('2026-04-11')))->toBe(32);
});

it('keeps loans receivable equal to the schedule after any sequence of repayments', function () {
    $loan = $this->loans->disburse(($this->approvedLoan)(20_000, 6), $this->treasurer, ($this->day)('2026-02-10'));

    mt_srand(5);
    $owed = $loan->fresh()->outstandingTotal()->cents;
    while ($owed > 0) {
        $pay = min($owed, mt_rand(1_000, 400_000));
        $this->loans->repay($loan, Money::cents($pay), now());
        $owed -= $pay;

        $fresh = $loan->fresh();
        expect($this->ledger->balance($this->chama, AccountCode::LoansReceivable, $this->ann->id)->cents)
            ->toBe($fresh->outstandingPrincipal()->cents)
            ->and($fresh->outstandingTotal()->cents)->toBe($owed);
    }

    expect($loan->fresh()->status)->toBe(LoanStatus::Settled)
        ->and($this->ledger->verify($this->chama))->toBe([]);
});
