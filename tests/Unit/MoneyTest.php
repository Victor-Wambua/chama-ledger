<?php

declare(strict_types=1);

use App\Support\Money;

it('parses decimal strings without touching floats', function (string $input, int $cents) {
    expect(Money::parse($input)->cents)->toBe($cents);
})->with([
    ['1500', 150_000],
    ['1,500.50', 150_050],
    ['KES 1,500.5', 150_050],
    ['0.07', 7],
    ['19.99', 1_999],
    ['-20', -2_000],
]);

it('rejects amounts with sub-cent precision or junk', function (string $input) {
    Money::parse($input);
})->with(['1.234', 'abc', '', '1..5', '1,5,0.0.0'])->throws(InvalidArgumentException::class);

it('formats for display', function () {
    expect(Money::cents(150_000)->format())->toBe('KES 1,500.00')
        ->and(Money::cents(5)->format(false))->toBe('0.05')
        ->and(Money::cents(-2_000)->format())->toBe('-KES 20.00');
});

it('does arithmetic in cents', function () {
    $a = Money::kes(10);

    expect($a->add(Money::cents(5))->cents)->toBe(1_005)
        ->and($a->sub(Money::kes(11))->cents)->toBe(-100)
        ->and($a->times(3)->cents)->toBe(3_000)
        ->and($a->negate()->isNegative())->toBeTrue()
        ->and(Money::zero()->isZero())->toBeTrue()
        ->and($a->min(Money::kes(2))->cents)->toBe(200)
        ->and($a->max(Money::kes(2))->cents)->toBe(1_000);
});

it('refuses to overflow silently', function () {
    Money::cents(PHP_INT_MAX)->add(Money::cents(1));
})->throws(OverflowException::class);

it('applies basis points with half-up rounding', function (int $cents, int $bps, int $expected) {
    expect(Money::cents($cents)->bps($bps)->cents)->toBe($expected);
})->with([
    [100_000, 1_000, 10_000],   // 10% of KES 1,000
    [1_005, 1_000, 101],        // 100.5 -> 101 (half up)
    [1_004, 1_000, 100],        // 100.4 -> 100
    [333, 250, 8],              // 8.325 -> 8
    [-1_005, 1_000, -101],      // symmetric for negatives
]);

it('splits so that the last share absorbs the remainder', function () {
    $shares = Money::cents(100_000)->split(3);

    expect(array_map(fn (Money $m) => $m->cents, $shares))->toBe([33_333, 33_333, 33_334]);
});

it('allocates by largest remainder and always conserves the total', function () {
    $parts = Money::cents(100)->allocate([1, 1, 1]);
    expect(array_map(fn (Money $m) => $m->cents, $parts))->toBe([34, 33, 33]);

    mt_srand(7);
    for ($i = 0; $i < 300; $i++) {
        $total = mt_rand(0, 5_000_000);
        $ratios = array_map(fn () => mt_rand(0, 40), range(1, mt_rand(1, 9)));
        if (array_sum($ratios) === 0) {
            continue;
        }
        $sum = array_sum(array_map(fn (Money $m) => $m->cents, Money::cents($total)->allocate($ratios)));
        expect($sum)->toBe($total);
    }
});

it('rejects impossible splits and allocations', function () {
    expect(fn () => Money::kes(1)->split(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::kes(1)->allocate([]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::kes(1)->allocate([0, 0]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::kes(-1)->allocate([1, 1]))->toThrow(InvalidArgumentException::class);
});
