<?php

declare(strict_types=1);

use App\Enums\LoanMethod;
use App\Loans\LoanScheduleCalculator;
use App\Loans\ScheduledInstallment;
use App\Support\Money;
use Carbon\CarbonImmutable;

/** @return array<int, array{int, int, int}> number => [principal, interest, total] in cents */
function rows(array $schedule): array
{
    $out = [];
    foreach ($schedule as $r) {
        /** @var ScheduledInstallment $r */
        $out[$r->number] = [$r->principal->cents, $r->interest->cents, $r->total()->cents];
    }

    return $out;
}

beforeEach(fn () => $this->calc = new LoanScheduleCalculator);

it('flat: KES 10,000 at 10% a month for 3 months (hand-computed)', function () {
    // Interest = 10,000 x 10% x 3 = 3,000, so 1,000 a month.
    // Principal 10,000 / 3 = 3,333.33 with the last instalment taking the extra cent.
    $s = $this->calc->generate(Money::kes(10_000), LoanMethod::Flat, 1_000, 3, CarbonImmutable::parse('2026-01-15'));

    expect(rows($s))->toBe([
        1 => [333_333, 100_000, 433_333],
        2 => [333_333, 100_000, 433_333],
        3 => [333_334, 100_000, 433_334],
    ])->and($s[0]->dueOn->toDateString())->toBe('2026-02-15')
        ->and($s[2]->dueOn->toDateString())->toBe('2026-04-15');
});

it('flat: interest that does not divide evenly is rounded once and the last month absorbs it', function () {
    // KES 1,000.01 at 2.5% a month for 3 months: 100,001 x 250 x 3 / 10,000 = 7,500.075 cents, rounded once to 7,500.
    // That is 2,500 a month. Principal 100,001 / 3 = 33,333 with the last instalment taking the extra 2 cents.
    $s = $this->calc->generate(Money::cents(100_001), LoanMethod::Flat, 250, 3, CarbonImmutable::parse('2026-01-15'));

    expect(rows($s))->toBe([
        1 => [33_333, 2_500, 35_833],
        2 => [33_333, 2_500, 35_833],
        3 => [33_335, 2_500, 35_835],
    ]);
});

it('reducing: KES 10,000 at 10% a month for 3 months (hand-computed)', function () {
    // EMI = 10,000 x 0.1 / (1 - 1.1^-3) = 4,021.15
    // M1: interest 1,000.00, principal 3,021.15, balance 6,978.85
    // M2: interest   697.885 -> 697.89, principal 3,323.26, balance 3,655.59
    // M3: interest   365.559 -> 365.56, principal = remaining balance 3,655.59
    $s = $this->calc->generate(Money::kes(10_000), LoanMethod::Reducing, 1_000, 3, CarbonImmutable::parse('2026-01-15'));

    expect(rows($s))->toBe([
        1 => [302_115, 100_000, 402_115],
        2 => [332_326, 69_789, 402_115],
        3 => [365_559, 36_556, 402_115],
    ]);
});

it('reducing: KES 12,000 at 2% a month for 12 months, last instalment absorbs the rounding', function () {
    // EMI = 12,000 x 0.02 / (1 - 1.02^-12) = 1,134.72
    // M1: interest 240.00, principal 894.72, balance 11,105.28; M2: interest 222.1056 -> 222.11.
    $s = $this->calc->generate(Money::kes(12_000), LoanMethod::Reducing, 200, 12, CarbonImmutable::parse('2026-01-31'));
    $r = rows($s);

    expect($r[1])->toBe([89_472, 24_000, 113_472])
        ->and($r[2])->toBe([91_261, 22_211, 113_472])
        ->and($r[11])->toBe([109_066, 4_406, 113_472])
        ->and($r[12])->toBe([111_242, 2_225, 113_467])   // 5 cents less than the others
        ->and(array_sum(array_column($r, 1)))->toBe(161_659);
});

it('reducing with a zero rate is a plain split', function () {
    $s = $this->calc->generate(Money::cents(100_000), LoanMethod::Reducing, 0, 3, CarbonImmutable::parse('2026-01-15'));

    expect(rows($s))->toBe([1 => [33_333, 0, 33_333], 2 => [33_333, 0, 33_333], 3 => [33_334, 0, 33_334]]);
});

it('a single instalment repays the whole principal plus one month of interest', function (LoanMethod $method) {
    $s = $this->calc->generate(Money::kes(5_000), $method, 500, 1, CarbonImmutable::parse('2026-01-15'));

    expect(rows($s))->toBe([1 => [500_000, 25_000, 525_000]]);
})->with([LoanMethod::Flat, LoanMethod::Reducing]);

it('clamps due dates to the end of short months without drifting', function () {
    $s = $this->calc->generate(Money::kes(3_000), LoanMethod::Flat, 100, 3, CarbonImmutable::parse('2026-01-31'));

    expect(array_map(fn ($r) => $r->dueOn->toDateString(), $s))->toBe(['2026-02-28', '2026-03-31', '2026-04-30']);
});

it('never creates or loses a cent: principal always sums to the amount lent (randomised)', function () {
    mt_srand(2026);
    for ($i = 0; $i < 400; $i++) {
        $principal = Money::cents(mt_rand(1_00, 50_000_000));
        $months = mt_rand(1, 36);
        $bps = mt_rand(0, 2_500);
        $method = mt_rand(0, 1) ? LoanMethod::Flat : LoanMethod::Reducing;

        $s = $this->calc->generate($principal, $method, $bps, $months, CarbonImmutable::parse('2026-01-15'));

        expect($s)->toHaveCount($months)
            ->and(array_sum(array_map(fn ($r) => $r->principal->cents, $s)))->toBe($principal->cents);

        foreach ($s as $row) {
            expect($row->principal->cents)->toBeGreaterThanOrEqual(0)->and($row->interest->cents)->toBeGreaterThanOrEqual(0);
        }

        if ($method === LoanMethod::Flat) {
            $expectedInterest = Money::roundedDivide($principal->cents * $bps * $months, 10_000);
            expect(array_sum(array_map(fn ($r) => $r->interest->cents, $s)))->toBe($expectedInterest);
        }
    }
});

it('rejects impossible terms', function () {
    expect(fn () => $this->calc->generate(Money::zero(), LoanMethod::Flat, 100, 3, now()))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->calc->generate(Money::kes(1), LoanMethod::Flat, 100, 0, now()))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->calc->generate(Money::kes(1), LoanMethod::Flat, -1, 3, now()))->toThrow(InvalidArgumentException::class);
});
