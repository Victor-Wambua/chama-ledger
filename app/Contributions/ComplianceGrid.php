<?php

declare(strict_types=1);

namespace App\Contributions;

use App\Enums\ContributionKind;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Member;
use App\Support\Money;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Members by months: who paid what was due, and when. */
final class ComplianceGrid
{
    public const PAID = 'paid';

    public const LATE = 'late';

    public const PARTIAL = 'partial';

    public const MISSED = 'missed';

    public const DUE = 'due';

    public const NONE = 'none';

    public function __construct(private readonly ContributionService $contributions) {}

    /**
     * @return array{periods: list<string>, rows: list<array{member: Member, cells: array<string, array{state: string, paid: Money, expected: Money}>}>, rate: int}
     */
    public function build(Chama $chama, CarbonInterface $today, int $months = 12): array
    {
        $today = CarbonImmutable::instance($today);
        $periods = Period::range($today->subMonthsNoOverflow($months - 1), $today);
        $members = Member::query()->where('chama_id', $chama->id)->where('active', true)->orderBy('member_no')->get();

        /** @var Collection<int, Collection<int, Contribution>> $byMember */
        $byMember = Contribution::query()->counted()
            ->where('chama_id', $chama->id)->where('kind', ContributionKind::Savings->value)
            ->whereIn('period', $periods)->get()->groupBy('member_id');

        $rows = [];
        $due = 0;
        $good = 0;
        foreach ($members as $member) {
            $mine = $byMember->get($member->id, collect())->groupBy('period');
            $cells = [];
            foreach ($periods as $period) {
                $expected = $this->contributions->expected($chama, $member, $period);
                $payments = $mine->get($period, collect());
                $paid = Money::cents((int) $payments->sum('amount_cents'));
                $state = $this->state($chama, $period, $today, $expected, $paid, $payments);
                $cells[$period] = ['state' => $state, 'paid' => $paid, 'expected' => $expected];

                if (in_array($state, [self::PAID, self::LATE, self::PARTIAL, self::MISSED], true)) {
                    $due++;
                    $good += $state === self::PAID ? 1 : 0;
                }
            }
            $rows[] = ['member' => $member, 'cells' => $cells];
        }

        return ['periods' => $periods, 'rows' => $rows, 'rate' => $due === 0 ? 100 : intdiv($good * 100, $due)];
    }

    /** @param Collection<int, Contribution> $payments */
    private function state(Chama $chama, string $period, CarbonImmutable $today, Money $expected, Money $paid, Collection $payments): string
    {
        if ($expected->isZero()) {
            return self::NONE;
        }

        $graceEnds = $chama->graceEnds($period);
        if ($paid->cents >= $expected->cents) {
            $lastPaid = $payments->max(fn (Contribution $c) => $c->paid_on);

            return $lastPaid !== null && $lastPaid->greaterThan($graceEnds) ? self::LATE : self::PAID;
        }
        if ($today->lessThanOrEqualTo($graceEnds)) {
            return self::DUE;
        }

        return $paid->isPositive() ? self::PARTIAL : self::MISSED;
    }
}
