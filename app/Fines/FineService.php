<?php

declare(strict_types=1);

namespace App\Fines;

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\ContributionKind;
use App\Enums\FineKind;
use App\Enums\FineStatus;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Fine;
use App\Models\Member;
use App\Models\User;
use App\Support\Money;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class FineService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly ContributionService $contributions,
    ) {}

    /** Fines are booked as income when imposed (Dr fines receivable, Cr fine income). */
    public function impose(
        Chama $chama,
        Member $member,
        FineKind $kind,
        Money $amount,
        string $reason,
        CarbonInterface $on,
        ?string $period = null,
        ?User $by = null,
    ): Fine {
        if (! $amount->isPositive()) {
            throw new LedgerException('A fine must be more than zero.');
        }

        return DB::transaction(function () use ($chama, $member, $kind, $amount, $reason, $on, $period, $by): Fine {
            $entry = $this->ledger->post($chama, $on, "Fine: {$reason} ({$member->name})", [
                Line::debit(AccountCode::FinesReceivable, $amount, $member),
                Line::credit(AccountCode::FineIncome, $amount),
            ], by: $by);

            return Fine::query()->create([
                'chama_id' => $chama->id,
                'member_id' => $member->id,
                'kind' => $kind,
                'period' => $period,
                'reason' => $reason,
                'amount_cents' => $amount->cents,
                'paid_cents' => 0,
                'status' => FineStatus::Unpaid,
                'imposed_on' => $on->toDateString(),
                'imposed_entry_id' => $entry->id,
            ]);
        });
    }

    public function pay(Fine $fine, Money $amount, CarbonInterface $on, ?User $by = null): Fine
    {
        return DB::transaction(function () use ($fine, $amount, $on, $by): Fine {
            $fine = Fine::query()->lockForUpdate()->findOrFail($fine->id);
            if ($fine->status !== FineStatus::Unpaid) {
                throw new LedgerException('This fine is not open.');
            }
            if (! $amount->isPositive() || $amount->greaterThan($fine->outstanding())) {
                throw new LedgerException('Payment must be between 1 cent and the amount outstanding.');
            }

            $chama = Chama::query()->findOrFail($fine->chama_id);
            $member = Member::query()->findOrFail($fine->member_id);
            $this->ledger->post($chama, $on, "Fine paid: {$fine->reason} ({$member->name})", [
                Line::debit(AccountCode::Cash, $amount),
                Line::credit(AccountCode::FinesReceivable, $amount, $member),
            ], $fine, $by);

            $paid = (int) $fine->paid_cents + $amount->cents;
            $fine->update([
                'paid_cents' => $paid,
                'status' => $paid >= (int) $fine->amount_cents ? FineStatus::Paid : FineStatus::Unpaid,
            ]);

            return $fine;
        });
    }

    /** Forgive what is still owed. The original fine entry stays; a second entry cancels the receivable. */
    public function waive(Fine $fine, string $reason, ?User $by = null): Fine
    {
        return DB::transaction(function () use ($fine, $reason, $by): Fine {
            $fine = Fine::query()->lockForUpdate()->findOrFail($fine->id);
            if ($fine->status !== FineStatus::Unpaid) {
                throw new LedgerException('Only an open fine can be waived.');
            }

            $chama = Chama::query()->findOrFail($fine->chama_id);
            $member = Member::query()->findOrFail($fine->member_id);
            $this->ledger->post($chama, now(), "Fine waived: {$fine->reason} ({$member->name}) — {$reason}", [
                Line::debit(AccountCode::FineIncome, $fine->outstanding()),
                Line::credit(AccountCode::FinesReceivable, $fine->outstanding(), $member),
            ], $fine, $by);

            $fine->update(['status' => FineStatus::Waived, 'waived_at' => now()]);

            return $fine;
        });
    }

    /**
     * Fine every member who had not paid a month's full contribution by the end
     * of its grace period. Idempotent: a member is fined at most once per month,
     * so the scheduler can run this every day. Only the last few months are
     * considered, so switching it on never fines a member for ancient history.
     *
     * @return int number of fines created
     */
    public function applyLateContributionFines(Chama $chama, CarbonInterface $today, int $lookbackMonths = 2): int
    {
        if ($chama->lateFine()->isZero()) {
            return 0;
        }

        $today = CarbonImmutable::instance($today)->startOfDay();
        $created = 0;
        $periods = Period::range($today->subMonthsNoOverflow($lookbackMonths), $today);

        foreach ($periods as $period) {
            $graceEnds = $chama->graceEnds($period);
            if ($graceEnds->greaterThanOrEqualTo($today)) {
                continue; // grace not over yet
            }

            $members = Member::query()->where('chama_id', $chama->id)->where('active', true)->get();
            foreach ($members as $member) {
                $expected = $this->contributions->expected($chama, $member, $period);
                if ($expected->isZero() || $member->joined_on->greaterThan($graceEnds)) {
                    continue;
                }
                if (Fine::query()->where('member_id', $member->id)->where('kind', FineKind::LateContribution->value)->where('period', $period)->exists()) {
                    continue;
                }

                $paidInTime = Money::cents((int) Contribution::query()->counted()
                    ->where('member_id', $member->id)->where('kind', ContributionKind::Savings->value)
                    ->where('period', $period)->where('paid_on', '<=', $graceEnds->toDateString())
                    ->sum('amount_cents'));

                if ($paidInTime->lessThan($expected)) {
                    $this->impose(
                        $chama, $member, FineKind::LateContribution, $chama->lateFine(),
                        'Late contribution for '.Period::label($period), $graceEnds->addDay(), $period,
                    );
                    $created++;
                }
            }
        }

        return $created;
    }
}
