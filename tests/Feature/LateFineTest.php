<?php

declare(strict_types=1);

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\FineKind;
use App\Enums\FineStatus;
use App\Fines\FineService;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Models\Fine;
use App\Models\Member;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    ['chama' => $this->chama, 'members' => [$this->ann, $this->bob]] = chamaWithOfficers(['cycle_started_on' => '2026-01-01'], 2);
    $this->contributions = app(ContributionService::class);
    $this->fines = app(FineService::class);
    $this->ledger = app(LedgerService::class);
});

it('fines members who had not paid by the end of the grace period, and only those', function () {
    $this->contributions->record($this->chama, $this->ann, Money::kes(1_000), CarbonImmutable::parse('2026-03-08'));
    // Officers are members too: pay for them so only Bob is late.
    foreach (Member::query()->where('chama_id', $this->chama->id)->whereNot('id', $this->bob->id)->get() as $m) {
        $this->contributions->record($this->chama, $m, Money::kes(3_000), CarbonImmutable::parse('2026-03-08'));
    }

    $count = $this->fines->applyLateContributionFines($this->chama, CarbonImmutable::parse('2026-03-16'), 0);

    expect($count)->toBe(1)
        ->and(Fine::query()->first()->member_id)->toBe($this->bob->id)
        ->and(Fine::query()->first()->amount_cents)->toBe(10_000)
        ->and($this->ledger->balance($this->chama, AccountCode::FinesReceivable, $this->bob->id)->cents)->toBe(10_000)
        ->and($this->ledger->balance($this->chama, AccountCode::FineIncome)->cents)->toBe(10_000);
});

it('does not fine before the grace period is over', function () {
    expect($this->fines->applyLateContributionFines($this->chama, CarbonImmutable::parse('2026-03-15'), 0))->toBe(0);
});

it('is idempotent: running the command twice fines nobody twice', function () {
    $first = $this->artisan('chama:apply-late-fines', ['--date' => '2026-03-20'])->run();
    $before = Fine::query()->count();
    $second = $this->artisan('chama:apply-late-fines', ['--date' => '2026-03-21'])->run();

    expect($before)->toBeGreaterThan(0)
        ->and(Fine::query()->count())->toBe($before)
        ->and($first)->toBe(0)->and($second)->toBe(0);
});

it('still fines a member who paid, but after the deadline', function () {
    foreach (Member::query()->where('chama_id', $this->chama->id)->get() as $m) {
        $this->contributions->record($this->chama, $m, Money::kes(1_000), CarbonImmutable::parse('2026-03-25'), period: '2026-03');
    }

    expect($this->fines->applyLateContributionFines($this->chama, CarbonImmutable::parse('2026-03-26'), 0))->toBe(5);
});

it('looks back only a couple of months so switching it on does not fine ancient history', function () {
    $count = $this->fines->applyLateContributionFines($this->chama, CarbonImmutable::parse('2026-06-30'), 2);

    // May, June (grace over) and April: three periods x five members.
    expect($count)->toBe(15);
});

it('does nothing when the chama charges no late fine', function () {
    $this->chama->update(['late_fine_cents' => 0]);

    expect($this->fines->applyLateContributionFines($this->chama, CarbonImmutable::parse('2026-03-20')))->toBe(0);
});

it('lets a member pay a fine in parts, and books the cash', function () {
    $fine = $this->fines->impose($this->chama, $this->ann, FineKind::MeetingAbsence, Money::kes(200), 'Absent from AGM', now());

    $this->fines->pay($fine, Money::kes(50), now());
    $fine->refresh();
    expect($fine->status)->toBe(FineStatus::Unpaid)->and($fine->outstanding()->cents)->toBe(15_000);

    $this->fines->pay($fine, Money::kes(150), now());
    expect($fine->fresh()->status)->toBe(FineStatus::Paid)
        ->and($this->ledger->balance($this->chama, AccountCode::FinesReceivable, $this->ann->id)->cents)->toBe(0)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(20_000);
});

it('rejects overpaying a fine', function () {
    $fine = $this->fines->impose($this->chama, $this->ann, FineKind::Other, Money::kes(100), 'x', now());

    $this->fines->pay($fine, Money::kes(101), now());
})->throws(LedgerException::class);

it('waives only what is still owed, leaving the original entry in the books', function () {
    $fine = $this->fines->impose($this->chama, $this->ann, FineKind::Other, Money::kes(100), 'x', now());
    $this->fines->pay($fine, Money::kes(40), now());
    $this->fines->waive($fine, 'Hardship');

    expect($fine->fresh()->status)->toBe(FineStatus::Waived)
        ->and($this->ledger->balance($this->chama, AccountCode::FinesReceivable)->cents)->toBe(0)
        ->and($this->ledger->balance($this->chama, AccountCode::FineIncome)->cents)->toBe(4_000)
        ->and($this->ledger->verify($this->chama))->toBe([]);
});
