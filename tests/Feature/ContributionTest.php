<?php

declare(strict_types=1);

use App\Contributions\ComplianceGrid;
use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\ContributionKind;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Models\Contribution;
use App\Models\Member;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    ['chama' => $this->chama, 'members' => [$this->ann, $this->bob]] = chamaWithOfficers(['cycle_started_on' => '2026-01-01']);
    $this->svc = app(ContributionService::class);
    $this->ledger = app(LedgerService::class);
    $this->day = fn (string $d) => CarbonImmutable::parse($d);
});

it('records a contribution and posts cash against member savings', function () {
    $rows = $this->svc->record($this->chama, $this->ann, Money::kes(1_000), ($this->day)('2026-01-08'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->period)->toBe('2026-01')
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(100_000)
        ->and($this->ledger->balance($this->chama, AccountCode::MemberSavings, $this->ann->id)->cents)->toBe(100_000)
        ->and($this->ledger->balance($this->chama, AccountCode::MemberSavings, $this->bob->id)->cents)->toBe(0);
});

it('allocates a big payment to the oldest unpaid months first, with one ledger entry', function () {
    $this->svc->record($this->chama, $this->ann, Money::kes(500), ($this->day)('2026-01-08'));      // Jan short by 500
    $rows = $this->svc->record($this->chama, $this->ann, Money::kes(2_300), ($this->day)('2026-03-05')); // Mar payment, Jan+Feb arrears

    expect($rows->pluck('amount_cents', 'period')->all())->toBe([
        '2026-01' => 50_000,   // clears January
        '2026-02' => 100_000,  // clears February
        '2026-03' => 80_000,   // remainder: part of March
    ])->and($rows->pluck('journal_entry_id')->unique())->toHaveCount(1)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(280_000);
});

it('puts any surplus into the month the money arrived', function () {
    $rows = $this->svc->record($this->chama, $this->ann, Money::kes(1_800), ($this->day)('2026-01-08'));

    expect($rows->pluck('amount_cents', 'period')->all())->toBe(['2026-01' => 180_000]);
});

it('honours an explicit month and the merry-go-round kind', function () {
    $a = $this->svc->record($this->chama, $this->ann, Money::kes(1_000), ($this->day)('2026-03-01'), period: '2026-01');
    $b = $this->svc->record($this->chama, $this->ann, Money::kes(500), ($this->day)('2026-03-01'), ContributionKind::MerryGoRound);

    expect($a[0]->period)->toBe('2026-01')
        ->and($b[0]->kind)->toBe(ContributionKind::MerryGoRound)
        ->and($this->ledger->balance($this->chama, AccountCode::MerryGoRoundPot)->cents)->toBe(50_000);
});

it('rejects zero amounts and members of other chamas', function () {
    expect(fn () => $this->svc->record($this->chama, $this->ann, Money::zero(), now()))->toThrow(LedgerException::class);

    $foreign = Member::factory()->create();
    expect(fn () => $this->svc->record($this->chama, $foreign, Money::kes(1), now()))->toThrow(LedgerException::class);
});

it('voids a payment with a reversing entry, covering every month it was spread over', function () {
    $this->svc->record($this->chama, $this->ann, Money::kes(500), ($this->day)('2026-01-08'));
    $rows = $this->svc->record($this->chama, $this->ann, Money::kes(2_000), ($this->day)('2026-03-05'));

    $this->svc->void($rows[0], 'Entered against the wrong member');

    expect(Contribution::query()->counted()->count())->toBe(1)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(50_000)
        ->and($this->ledger->verify($this->chama))->toBe([])
        ->and(fn () => $this->svc->void($rows[0], 'again'))->toThrow(LedgerException::class);
});

it('expects nothing from a member before they joined or after they left', function () {
    $late = Member::factory()->for($this->chama)->create(['joined_on' => '2026-03-15']);

    expect($this->svc->expected($this->chama, $late, '2026-02')->cents)->toBe(0)
        ->and($this->svc->expected($this->chama, $late, '2026-03')->cents)->toBe(100_000);

    $late->update(['active' => false]);
    expect($this->svc->expected($this->chama, $late->fresh(), '2026-03')->cents)->toBe(0);
});

it('builds the compliance grid with paid, late, partial, missed and due states', function () {
    // Today is 20 Mar 2026. Due day 10 + 5 grace = 15th.
    $this->svc->record($this->chama, $this->ann, Money::kes(1_000), ($this->day)('2026-01-09'), period: '2026-01');  // on time
    $this->svc->record($this->chama, $this->ann, Money::kes(1_000), ($this->day)('2026-02-20'), period: '2026-02');  // late
    $this->svc->record($this->chama, $this->bob, Money::kes(400), ($this->day)('2026-02-09'), period: '2026-02');    // partial

    $grid = app(ComplianceGrid::class)->build($this->chama, ($this->day)('2026-03-20'), 3);
    $ann = collect($grid['rows'])->firstWhere('member.id', $this->ann->id)['cells'];
    $bob = collect($grid['rows'])->firstWhere('member.id', $this->bob->id)['cells'];

    expect($grid['periods'])->toBe(['2026-01', '2026-02', '2026-03'])
        ->and($ann['2026-01']['state'])->toBe('paid')
        ->and($ann['2026-02']['state'])->toBe('late')
        ->and($ann['2026-03']['state'])->toBe('missed')
        ->and($bob['2026-01']['state'])->toBe('missed')
        ->and($bob['2026-02']['state'])->toBe('partial');

    $early = app(ComplianceGrid::class)->build($this->chama, ($this->day)('2026-03-12'), 1);
    expect(collect($early['rows'])->firstWhere('member.id', $this->ann->id)['cells']['2026-03']['state'])->toBe('due');
});
