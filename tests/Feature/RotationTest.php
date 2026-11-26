<?php

declare(strict_types=1);

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\ContributionKind;
use App\Enums\SlotStatus;
use App\Enums\SwapStatus;
use App\Ledger\LedgerService;
use App\Models\Member;
use App\Models\MgrSlot;
use App\Rotation\RotationException;
use App\Rotation\RotationService;
use App\Support\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    ['chama' => $this->chama, 'chair' => $this->chair, 'treasurer' => $this->treasurer, 'secretary' => $this->secretary, 'members' => $this->members]
        = chamaWithOfficers(['mgr_contribution_cents' => 50_000], 2);   // 5 members, KES 500 each, pot KES 2,500
    $this->rotation = app(RotationService::class);
    $this->ledger = app(LedgerService::class);

    $this->fillPot = function (int $rounds = 1) {
        foreach (Member::query()->where('chama_id', $this->chama->id)->get() as $m) {
            app(ContributionService::class)->record($this->chama, $m, Money::kes(500 * $rounds), CarbonImmutable::parse('2026-01-05'), ContributionKind::MerryGoRound);
        }
    };
});

it('generates one payout per active member, one a month, in membership order', function () {
    $slots = $this->rotation->generate($this->chama, CarbonImmutable::parse('2026-01-17'));

    expect($slots)->toHaveCount(5)
        ->and($slots->pluck('position')->all())->toBe([1, 2, 3, 4, 5])
        ->and($slots[0]->payout_month->toDateString())->toBe('2026-01-01')
        ->and($slots[4]->payout_month->toDateString())->toBe('2026-05-01')
        ->and($slots->pluck('member_id')->unique())->toHaveCount(5)
        ->and($slots->pluck('member_id')->all())->toBe(Member::query()->orderBy('member_no')->pluck('id')->all());
});

it('skips inactive members', function () {
    $this->members[0]->update(['active' => false]);

    expect($this->rotation->generate($this->chama, now()))->toHaveCount(4);
});

it('draws a repeatable random order from a seed', function () {
    $a = $this->rotation->generate($this->chama, now(), 42)->pluck('member_id')->all();
    $b = $this->rotation->generate($this->chama, now(), 42)->pluck('member_id')->all();
    $c = $this->rotation->generate($this->chama, now(), 7)->pluck('member_id')->all();

    expect($a)->toBe($b)->and(count(array_unique($a)))->toBe(5)->and($a)->not->toBe($c);
});

it('refuses to redraw once a payout has been made', function () {
    $this->rotation->generate($this->chama, now());
    ($this->fillPot)();
    $this->rotation->payout($this->rotation->nextSlot($this->chama), $this->treasurer, now());

    $this->rotation->generate($this->chama, now());
})->throws(RotationException::class, 'already been made');

it('pays the pot to the member whose turn it is, and books it', function () {
    $this->rotation->generate($this->chama, CarbonImmutable::parse('2026-01-01'));
    ($this->fillPot)();

    $slot = $this->rotation->payout($this->rotation->nextSlot($this->chama), $this->treasurer, CarbonImmutable::parse('2026-01-31'));

    expect($slot->status)->toBe(SlotStatus::Paid)->and($slot->paid_cents)->toBe(250_000)
        ->and($this->ledger->balance($this->chama, AccountCode::MerryGoRoundPot)->cents)->toBe(0)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(0)
        ->and($this->rotation->nextSlot($this->chama)->position)->toBe(2);
});

it('will not pay an incomplete pot, an out-of-order round, or on anyone else’s authority', function () {
    $slots = $this->rotation->generate($this->chama, CarbonImmutable::parse('2026-01-01'));

    expect(fn () => $this->rotation->payout($slots[0], $this->treasurer, now()))->toThrow(RotationException::class, 'not full');

    ($this->fillPot)(2);
    expect(fn () => $this->rotation->payout($slots[1], $this->treasurer, now()))->toThrow(RotationException::class, 'in order')
        ->and(fn () => $this->rotation->payout($slots[0], $this->chair, now()))->toThrow(RotationException::class, 'treasurer');

    $this->rotation->payout($slots[0], $this->treasurer, now());
    expect(fn () => $this->rotation->payout($slots[0]->fresh(), $this->treasurer, now()))->toThrow(RotationException::class, 'already');
});

it('lets a member ask to swap turns, and only the chairperson decides', function () {
    $slots = $this->rotation->generate($this->chama, CarbonImmutable::parse('2026-01-01'));
    $ann = $slots->firstWhere('member_id', $this->members[0]->id);
    $bob = $slots->firstWhere('member_id', $this->members[1]->id);

    $req = $this->rotation->requestSwap($ann, $bob, $this->members[0], 'Fees due in March');
    expect($req->status)->toBe(SwapStatus::Pending);

    expect(fn () => $this->rotation->decideSwap($req, $this->treasurer, true))->toThrow(RotationException::class, 'chairperson');

    $this->rotation->decideSwap($req, $this->chair, true);

    expect($req->fresh()->status)->toBe(SwapStatus::Approved)
        ->and($ann->fresh()->member_id)->toBe($this->members[1]->id)
        ->and($bob->fresh()->member_id)->toBe($this->members[0]->id)
        // months and positions do not move: the members do
        ->and($ann->fresh()->position)->toBe($ann->position);
});

it('rejects invalid swap requests', function () {
    $slots = $this->rotation->generate($this->chama, CarbonImmutable::parse('2026-01-01'));
    $ann = $slots->firstWhere('member_id', $this->members[0]->id);
    $bob = $slots->firstWhere('member_id', $this->members[1]->id);

    expect(fn () => $this->rotation->requestSwap($ann, $bob, $this->members[1]))->toThrow(RotationException::class, 'your own')
        ->and(fn () => $this->rotation->requestSwap($ann, $ann, $this->members[0]))->toThrow(RotationException::class);

    $this->rotation->requestSwap($ann, $bob, $this->members[0]);
    expect(fn () => $this->rotation->requestSwap($bob, $ann, $this->members[1]))->toThrow(RotationException::class, 'already');
});

it('leaves the rotation alone when a swap is rejected', function () {
    $slots = $this->rotation->generate($this->chama, CarbonImmutable::parse('2026-01-01'));
    $ann = $slots->firstWhere('member_id', $this->members[0]->id);
    $bob = $slots->firstWhere('member_id', $this->members[1]->id);
    $req = $this->rotation->requestSwap($ann, $bob, $this->members[0]);

    $this->rotation->decideSwap($req, $this->chair, false);

    expect($req->fresh()->status)->toBe(SwapStatus::Rejected)->and($ann->fresh()->member_id)->toBe($this->members[0]->id)
        ->and(MgrSlot::query()->count())->toBe(5);
});
