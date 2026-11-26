<?php

declare(strict_types=1);

use App\Loans\RepaymentAllocator;
use App\Models\LoanInstallment;
use App\Support\Money;

function installment(int $id, int $penalty, int $interest, int $principal): LoanInstallment
{
    $i = new LoanInstallment([
        'penalty_cents' => $penalty, 'interest_cents' => $interest, 'principal_cents' => $principal,
        'penalty_paid_cents' => 0, 'interest_paid_cents' => 0, 'principal_paid_cents' => 0,
    ]);
    $i->id = $id;

    return $i;
}

beforeEach(fn () => $this->allocator = new RepaymentAllocator);

it('pays penalty first, then interest, then principal', function () {
    $a = $this->allocator->allocate([installment(1, 5_000, 10_000, 30_000)], Money::cents(12_000));

    expect($a->penalty()->cents)->toBe(5_000)
        ->and($a->interest()->cents)->toBe(7_000)
        ->and($a->principal()->cents)->toBe(0)
        ->and($a->unallocated->cents)->toBe(0);
});

it('reaches principal only when penalty and interest are cleared', function () {
    $a = $this->allocator->allocate([installment(1, 5_000, 10_000, 30_000)], Money::cents(25_000));

    expect([$a->penalty()->cents, $a->interest()->cents, $a->principal()->cents])->toBe([5_000, 10_000, 10_000]);
});

it('clears the oldest instalment before touching the next', function () {
    $a = $this->allocator->allocate(
        [installment(1, 0, 10_000, 30_000), installment(2, 0, 10_000, 30_000)],
        Money::cents(50_000),
    );

    expect($a->parts)->toHaveCount(2)
        ->and([$a->parts[0]->interest->cents, $a->parts[0]->principal->cents])->toBe([10_000, 30_000])
        ->and([$a->parts[1]->interest->cents, $a->parts[1]->principal->cents])->toBe([10_000, 0]);
});

it('leaves an overpayment unallocated rather than inventing a place for it', function () {
    $a = $this->allocator->allocate([installment(1, 0, 1_000, 2_000)], Money::cents(5_000));

    expect($a->total()->cents)->toBe(3_000)->and($a->unallocated->cents)->toBe(2_000);
});

it('allocates exactly what was paid, across randomised schedules and payments', function () {
    mt_srand(11);
    for ($n = 0; $n < 300; $n++) {
        $installments = [];
        $owed = 0;
        for ($k = 1; $k <= mt_rand(1, 8); $k++) {
            $p = mt_rand(0, 20_000);
            $i = mt_rand(0, 20_000);
            $pr = mt_rand(1, 100_000);
            $installments[] = installment($k, $p, $i, $pr);
            $owed += $p + $i + $pr;
        }
        $paid = mt_rand(1, $owed + 5_000);

        $a = $this->allocator->allocate($installments, Money::cents($paid));

        expect($a->total()->cents + $a->unallocated->cents)->toBe($paid)
            ->and($a->total()->cents)->toBe(min($paid, $owed));
    }
});
