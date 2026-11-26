<?php

declare(strict_types=1);

namespace App\Contributions;

use App\Enums\AccountCode;
use App\Enums\ContributionKind;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Member;
use App\Models\User;
use App\Support\Money;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ContributionService
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * Record one payment from a member. Savings payments with no explicit month
     * are allocated to the oldest unpaid month first, and anything left over
     * counts towards the month the money arrived in. The whole payment is one
     * journal entry, however many months it covers.
     *
     * @return Collection<int, Contribution>
     */
    public function record(
        Chama $chama,
        Member $member,
        Money $amount,
        CarbonInterface $paidOn,
        ContributionKind $kind = ContributionKind::Savings,
        string $method = 'cash',
        ?string $reference = null,
        ?string $period = null,
        ?User $by = null,
        AccountCode $debit = AccountCode::Cash,
        ?int $mpesaTransactionId = null,
    ): Collection {
        if (! $amount->isPositive()) {
            throw new LedgerException('A contribution must be more than zero.');
        }
        if ($member->chama_id !== $chama->id) {
            throw new LedgerException('That member belongs to a different chama.');
        }

        return DB::transaction(function () use ($chama, $member, $amount, $paidOn, $kind, $method, $reference, $period, $by, $debit, $mpesaTransactionId): Collection {
            $splits = $this->splits($chama, $member, $amount, $paidOn, $kind, $period);

            $credit = $kind === ContributionKind::Savings ? AccountCode::MemberSavings : AccountCode::MerryGoRoundPot;
            $entry = $this->ledger->post(
                $chama,
                $paidOn,
                "{$kind->label()} from {$member->name}".($reference ? " ({$reference})" : ''),
                [Line::debit($debit, $amount, $member), Line::credit($credit, $amount, $member)],
                by: $by,
            );

            return collect($splits)->map(fn (Money $part, string $p): Contribution => Contribution::query()->create([
                'chama_id' => $chama->id,
                'member_id' => $member->id,
                'kind' => $kind,
                'period' => $p,
                'amount_cents' => $part->cents,
                'paid_on' => $paidOn->toDateString(),
                'method' => $method,
                'reference' => $reference,
                'journal_entry_id' => $entry->id,
                'mpesa_transaction_id' => $mpesaTransactionId,
                'recorded_by' => $by?->id,
            ]))->values();
        });
    }

    /**
     * Cancel a payment recorded in error. Every month the payment was spread
     * over is voided together, and the ledger gets one reversing entry.
     */
    public function void(Contribution $contribution, string $reason, ?User $by = null): void
    {
        DB::transaction(function () use ($contribution, $reason, $by): void {
            $group = Contribution::query()->where('journal_entry_id', $contribution->journal_entry_id)->get();
            if ($group->contains(fn (Contribution $c) => $c->voided_at !== null)) {
                throw new LedgerException('This payment has already been voided.');
            }

            $reversal = $this->ledger->reverse($contribution->journalEntry, $reason, by: $by);

            Contribution::query()->where('journal_entry_id', $contribution->journal_entry_id)
                ->update(['voided_at' => now(), 'void_entry_id' => $reversal->id]);
        });
    }

    /** What a member owes for a month: nothing before they joined or once inactive. */
    public function expected(Chama $chama, Member $member, string $period, ContributionKind $kind = ContributionKind::Savings): Money
    {
        $monthEnd = CarbonImmutable::createFromFormat('!Y-m', $period)->endOfMonth();
        if (! $member->active || $member->joined_on->greaterThan($monthEnd)) {
            return Money::zero();
        }

        return $kind === ContributionKind::Savings ? $chama->contribution() : $chama->mgrContribution();
    }

    /**
     * @return array<string, Money> period => amount
     */
    private function splits(Chama $chama, Member $member, Money $amount, CarbonInterface $paidOn, ContributionKind $kind, ?string $period): array
    {
        $paidPeriod = Period::of($paidOn);

        if ($period !== null) {
            return [$period => $amount];
        }
        if ($kind !== ContributionKind::Savings) {
            return [$paidPeriod => $amount];
        }

        $start = $member->joined_on->greaterThan($chama->cycle_started_on) ? $member->joined_on : $chama->cycle_started_on;
        $paidSoFar = Contribution::query()->counted()
            ->where('member_id', $member->id)->where('kind', ContributionKind::Savings->value)
            ->selectRaw('period, SUM(amount_cents) as total')->groupBy('period')->pluck('total', 'period');

        $remaining = $amount;
        $splits = [];
        foreach (Period::range($start, $paidOn) as $p) {
            if ($remaining->isZero()) {
                break;
            }
            $shortfall = $this->expected($chama, $member, $p)->sub(Money::cents((int) ($paidSoFar[$p] ?? 0)));
            if ($shortfall->isPositive()) {
                $take = $shortfall->min($remaining);
                $splits[$p] = $take;
                $remaining = $remaining->sub($take);
            }
        }

        if ($remaining->isPositive()) {
            $splits[$paidPeriod] = ($splits[$paidPeriod] ?? Money::zero())->add($remaining);
        }

        return $splits;
    }
}
