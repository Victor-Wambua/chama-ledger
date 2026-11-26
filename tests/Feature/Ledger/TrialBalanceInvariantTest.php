<?php

declare(strict_types=1);

use App\Enums\AccountCode;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Member;
use App\Support\Money;

/**
 * Property-style: throw thousands of random but valid postings at the ledger
 * and assert that the books never stop netting to zero.
 */
it('keeps the trial balance at zero across randomised postings', function (int $seed) {
    mt_srand($seed);
    $ledger = app(LedgerService::class);
    $chama = Chama::factory()->create();
    $members = Member::factory()->count(5)->for($chama)->create();
    $codes = AccountCode::cases();

    for ($i = 0; $i < 150; $i++) {
        // Build a random entry of 2..6 lines that balances by construction.
        $total = mt_rand(1, 9_000_000);
        $debitParts = Money::cents($total)->allocate(array_map(fn () => mt_rand(1, 10), range(1, mt_rand(1, 3))));
        $creditParts = Money::cents($total)->allocate(array_map(fn () => mt_rand(1, 10), range(1, mt_rand(1, 3))));

        $lines = [];
        foreach ($debitParts as $part) {
            if ($part->isPositive()) {
                $lines[] = Line::debit($codes[array_rand($codes)], $part, mt_rand(0, 1) ? $members->random() : null);
            }
        }
        foreach ($creditParts as $part) {
            if ($part->isPositive()) {
                $lines[] = Line::credit($codes[array_rand($codes)], $part, mt_rand(0, 1) ? $members->random() : null);
            }
        }
        if (count($lines) < 2) {
            continue;
        }

        $entry = $ledger->post($chama, now()->subDays(mt_rand(0, 400)), "random {$i}", $lines);

        if (mt_rand(1, 6) === 1) {
            $ledger->reverse($entry, 'random reversal');
        }
    }

    $tb = $ledger->trialBalance($chama);

    expect($tb->isBalanced())->toBeTrue()
        ->and($tb->totalDebits()->cents)->toBe($tb->totalCredits()->cents)
        ->and($ledger->verify($chama))->toBe([]);

    // Signed sum of every account (debits minus credits) is exactly zero too.
    $signed = collect($tb->rows)->sum(fn (array $r) => $r['debit']->cents - $r['credit']->cents);
    expect($signed)->toBe(0);
})->with([1, 2, 3, 42, 2026]);
