<?php

declare(strict_types=1);

namespace App\Rotation;

use App\Enums\AccountCode;
use App\Enums\Role;
use App\Enums\SlotStatus;
use App\Enums\SwapStatus;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Member;
use App\Models\MgrSlot;
use App\Models\MgrSwapRequest;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The merry-go-round: one member receives the whole pot each month, in turn. */
final class RotationService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Lay out one payout per active member, one a month, starting at $firstMonth.
     * With a seed the order is a repeatable shuffle (a "draw"); without one it
     * follows membership number. Refuses once any payout has been made.
     *
     * @return Collection<int, MgrSlot>
     */
    public function generate(Chama $chama, CarbonInterface $firstMonth, ?int $seed = null): Collection
    {
        return DB::transaction(function () use ($chama, $firstMonth, $seed): Collection {
            if (MgrSlot::query()->where('chama_id', $chama->id)->where('status', SlotStatus::Paid->value)->exists()) {
                throw new RotationException('A payout has already been made, so the rotation can no longer be redrawn.');
            }

            MgrSwapRequest::query()->where('chama_id', $chama->id)->delete();
            MgrSlot::query()->where('chama_id', $chama->id)->delete();

            $members = Member::query()->where('chama_id', $chama->id)->where('active', true)->orderBy('member_no')->get();
            if ($members->isEmpty()) {
                throw new RotationException('There are no active members to put in a rotation.');
            }
            if ($seed !== null) {
                $members = $this->shuffled($members->all(), $seed);
            }

            $start = CarbonImmutable::instance($firstMonth)->startOfMonth();

            return collect($members)->values()->map(fn (Member $m, int $i): MgrSlot => MgrSlot::query()->create([
                'chama_id' => $chama->id,
                'member_id' => $m->id,
                'position' => $i + 1,
                'payout_month' => $start->addMonthsNoOverflow($i)->toDateString(),
                'status' => SlotStatus::Scheduled,
            ]));
        });
    }

    /** What the winner of one round receives: every slot-holder's contribution. */
    public function potSize(Chama $chama): Money
    {
        $slots = MgrSlot::query()->where('chama_id', $chama->id)->count();

        return $chama->mgrContribution()->times($slots);
    }

    public function nextSlot(Chama $chama): ?MgrSlot
    {
        return MgrSlot::query()->where('chama_id', $chama->id)->where('status', SlotStatus::Scheduled->value)->orderBy('position')->first();
    }

    /** Hand the pot to the member whose turn it is. Treasurer only; rounds are paid strictly in order. */
    public function payout(MgrSlot $slot, Member $treasurer, CarbonInterface $on, ?User $by = null): MgrSlot
    {
        return DB::transaction(function () use ($slot, $treasurer, $on, $by): MgrSlot {
            $slot = MgrSlot::query()->lockForUpdate()->findOrFail($slot->id);
            $chama = Chama::query()->findOrFail($slot->chama_id);

            if ($treasurer->chama_id !== $chama->id || $treasurer->role !== Role::Treasurer) {
                throw new RotationException('Only the treasurer can pay out the pot.');
            }
            if ($slot->status !== SlotStatus::Scheduled) {
                throw new RotationException('This round has already been paid.');
            }
            if ($this->nextSlot($chama)?->id !== $slot->id) {
                throw new RotationException('Rounds are paid in order. Pay the earlier round first.');
            }

            $pot = $this->potSize($chama);
            if ($pot->isZero()) {
                throw new RotationException('The merry-go-round contribution is not set up for this chama.');
            }
            if ($this->ledger->balance($chama, AccountCode::MerryGoRoundPot)->lessThan($pot)) {
                throw new RotationException('The pot is not full yet. Not every member has paid their round contribution.');
            }

            $member = Member::query()->findOrFail($slot->member_id);
            $entry = $this->ledger->post($chama, $on, "Merry-go-round payout to {$member->name}", [
                Line::debit(AccountCode::MerryGoRoundPot, $pot),
                Line::credit(AccountCode::Cash, $pot),
            ], $slot, $by);

            $slot->update([
                'status' => SlotStatus::Paid,
                'paid_cents' => $pot->cents,
                'paid_on' => $on->toDateString(),
                'journal_entry_id' => $entry->id,
            ]);

            return $slot;
        });
    }

    /** A member asks to trade their turn with another member's. The chairperson decides. */
    public function requestSwap(MgrSlot $mine, MgrSlot $theirs, Member $requester, ?string $reason = null): MgrSwapRequest
    {
        if ($mine->member_id !== $requester->id) {
            throw new RotationException('You can only ask to swap your own turn.');
        }
        if ($mine->id === $theirs->id || $mine->chama_id !== $theirs->chama_id) {
            throw new RotationException('Choose another member’s turn in the same rotation.');
        }
        if ($mine->status !== SlotStatus::Scheduled || $theirs->status !== SlotStatus::Scheduled) {
            throw new RotationException('A turn that has already been paid cannot be swapped.');
        }
        $pending = MgrSwapRequest::query()->where('status', SwapStatus::Pending->value)
            ->where(fn ($q) => $q->whereIn('slot_id', [$mine->id, $theirs->id])->orWhereIn('with_slot_id', [$mine->id, $theirs->id]))
            ->exists();
        if ($pending) {
            throw new RotationException('One of these turns already has a swap request waiting.');
        }

        return MgrSwapRequest::query()->create([
            'chama_id' => $mine->chama_id,
            'slot_id' => $mine->id,
            'with_slot_id' => $theirs->id,
            'requested_by' => $requester->id,
            'reason' => $reason,
            'status' => SwapStatus::Pending,
        ]);
    }

    /** Chairperson only. Approving trades the two members; the months stay where they are. */
    public function decideSwap(MgrSwapRequest $request, Member $chair, bool $approve): MgrSwapRequest
    {
        return DB::transaction(function () use ($request, $chair, $approve): MgrSwapRequest {
            $request = MgrSwapRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($chair->chama_id !== $request->chama_id || $chair->role !== Role::Chairperson) {
                throw new RotationException('Only the chairperson can decide on a swap.');
            }
            if ($request->status !== SwapStatus::Pending) {
                throw new RotationException('This request has already been decided.');
            }

            if ($approve) {
                $a = MgrSlot::query()->lockForUpdate()->findOrFail($request->slot_id);
                $b = MgrSlot::query()->lockForUpdate()->findOrFail($request->with_slot_id);
                if ($a->status !== SlotStatus::Scheduled || $b->status !== SlotStatus::Scheduled) {
                    throw new RotationException('One of these turns has been paid since the request was made.');
                }
                [$memberA, $memberB] = [$a->member_id, $b->member_id];
                $a->update(['member_id' => $memberB]);
                $b->update(['member_id' => $memberA]);
            }

            $request->update([
                'status' => $approve ? SwapStatus::Approved : SwapStatus::Rejected,
                'decided_by' => $chair->id,
                'decided_at' => now(),
            ]);

            return $request;
        });
    }

    /**
     * Deterministic shuffle (Fisher-Yates driven by a seeded generator), so the
     * same seed always produces the same draw and the draw can be audited.
     *
     * @param  list<Member>  $members
     * @return list<Member>
     */
    private function shuffled(array $members, int $seed): array
    {
        mt_srand($seed);
        for ($i = count($members) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$members[$i], $members[$j]] = [$members[$j], $members[$i]];
        }
        mt_srand();

        return $members;
    }
}
