<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Contributions\ContributionService;
use App\Enums\Attendance;
use App\Enums\ContributionKind;
use App\Enums\FineStatus;
use App\Enums\LoanMethod;
use App\Enums\ResolutionOutcome;
use App\Enums\Role;
use App\Expenses\ExpenseService;
use App\Fines\FineService;
use App\Ledger\ChartOfAccounts;
use App\Loans\LoanService;
use App\Meetings\MeetingService;
use App\Models\Chama;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MgrSlot;
use App\Models\User;
use App\Mpesa\MpesaImportService;
use App\Rotation\RotationService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * A synthetic chama: 24 invented members, 18 months of monthly life, a handful
 * of loans (one in arrears), a merry-go-round rotation, minutes and an M-Pesa
 * import. Every name, number and amount is made up. Everything goes through
 * the same services the app uses, so the books balance by construction.
 */
class TumainiChamaSeeder extends Seeder
{
    private const NAMES = [
        'Wanjiru Kamau', 'Achieng Otieno', 'Njeri Mutua', 'Atieno Wekesa', 'Mwende Ndungu', 'Chebet Odhiambo',
        'Akinyi Kariuki', 'Wambui Mwangi', 'Nyambura Omondi', 'Adhiambo Njoroge', 'Muthoni Barasa', 'Kerubo Mugo',
        'Naliaka Cheruiyot', 'Wairimu Maina', 'Jebet Onyango', 'Auma Kilonzo', 'Nekesa Rotich', 'Mumbi Nyaga',
        'Cherono Simiyu', 'Awino Waweru', 'Wangari Mbugua', 'Moraa Kimani', 'Kwamboka Orwa', 'Syokau Musyoka',
    ];

    /** @var list<array{CarbonImmutable, int, \Closure}> */
    private array $events = [];

    private CarbonImmutable $today;

    private Chama $chama;

    /** @var array<int, Member> member number => member */
    private array $m = [];

    private User $treasurerUser;

    public function run(): void
    {
        config(['chama.notify' => false]);
        mt_srand(20260101);

        $this->today = CarbonImmutable::today();
        $start = $this->today->subMonthsNoOverflow(17)->startOfMonth();

        $this->createChamaAndMembers($start);

        $contributions = app(ContributionService::class);
        $fines = app(FineService::class);
        $loans = app(LoanService::class);
        $rotation = app(RotationService::class);
        $expenses = app(ExpenseService::class);
        $meetings = app(MeetingService::class);
        $mpesa = app(MpesaImportService::class);
        $by = $this->treasurerUser;
        $treasurer = $this->m[2];
        $chair = $this->m[1];
        $secretary = $this->m[3];

        $rotation->generate($this->chama, $start, 1);

        // ------------------------------------------------------------------ timeline
        $reliability = $this->reliability();
        $csvRows = [];     // month index => rows for the M-Pesa statement of that month
        $behind = [];      // member number => months missed and not yet made up

        for ($i = 0; $i < 18; $i++) {
            $month = $start->addMonthsNoOverflow($i);
            $period = $month->format('Y-m');
            $last = $i === 17;

            // Contributions: savings and merry-go-round, member by member.
            foreach ($this->m as $no => $member) {
                $profile = $reliability[$no];
                $skip = $profile === 'poor' ? mt_rand(1, 100) <= 14 : ($profile === 'sometimes' ? mt_rand(1, 100) <= 3 : false);
                $late = $profile !== 'reliable' && mt_rand(1, 100) <= ($profile === 'poor' ? 45 : 18);
                $day = $late ? mt_rand(17, 27) : mt_rand(2, 10);
                $date = $month->day(min($day, $month->daysInMonth));

                $method = ['mpesa', 'mpesa', 'mpesa', 'cash', 'bank'][mt_rand(0, 4)];
                $viaStatement = $i >= 16 && $method === 'mpesa';

                if ($skip) {
                    $behind[$no] = ($behind[$no] ?? 0) + 1;
                } else {
                    // A member who missed a month usually makes it up with the next payment.
                    $catchUp = ($behind[$no] ?? 0) > 0 && mt_rand(1, 100) <= 75 ? $behind[$no] : 0;
                    $behind[$no] = $catchUp > 0 ? 0 : ($behind[$no] ?? 0);
                    $amount = $this->chama->contribution()->times(1 + $catchUp);
                    $this->at($date, 20, function () use ($contributions, $member, $amount, $date, $method, $viaStatement, $i, &$csvRows, $by): void {
                        if ($viaStatement) {
                            $csvRows[$i][] = $this->csvRow($member, $amount, $date);
                        } else {
                            $contributions->record($this->chama, $member, $amount, $date, ContributionKind::Savings, $method, $method === 'mpesa' ? $this->receipt() : null, null, $by);
                        }
                    });
                }

                // The merry-go-round is paid by everyone, every month, at the meeting.
                $meetingDay = $month->day(min(11, $month->daysInMonth))->next('Saturday');
                $this->at($meetingDay, 21, fn () => $contributions->record($this->chama, $member, $this->chama->mgrContribution(), $meetingDay, ContributionKind::MerryGoRound, 'cash', null, $period, $by));
            }

            // Late fines, once grace has passed (the 16th).
            $fineDay = $month->day(16);
            $this->at($fineDay, 30, fn () => $fines->applyLateContributionFines($this->chama, $fineDay, 0));
            // Members pay last month's fines in the following month; a few never do.
            $this->at($month->day(21), 31, function () use ($fines, $month): void {
                foreach (Fine::query()->where('chama_id', $this->chama->id)->where('status', FineStatus::Unpaid->value)->where('imposed_on', '<', $month->startOfMonth()->toDateString())->get() as $fine) {
                    if (mt_rand(1, 100) <= 70) {
                        $fines->pay($fine, $fine->outstanding(), $month->day(21), $this->treasurerUser);
                    }
                }
            });

            // Monthly meeting with minutes.
            $this->at($meetingDay = $month->day(min(11, $month->daysInMonth))->next('Saturday'), 40, fn () => $this->meeting($meetings, $secretary, $meetingDay, $i));

            // Expenses.
            $this->at($month->day(12), 41, fn () => $expenses->record($this->chama, $month->day(12), 'Venue and refreshments', 'Tea and mandazi for the monthly meeting', Money::kes(mt_rand(12, 18) * 100), null, $by));
            if ($i % 3 === 1) {
                $this->at($month->day(14), 42, fn () => $expenses->record($this->chama, $month->day(14), 'Bank and M-Pesa charges', 'Paybill and withdrawal charges', Money::kes(mt_rand(5, 9) * 100), null, $by));
            }
            if ($i === 5 || $i === 12) {
                $this->at($month->day(9), 43, fn () => $expenses->record($this->chama, $month->day(9), 'Stationery and printing', 'Receipt books and a new ledger file', Money::kes(850), 'RCP-'.mt_rand(1000, 9999), $by));
            }
            if ($i === 9) {
                $this->at($month->day(20), 43, fn () => $expenses->record($this->chama, $month->day(20), 'Welfare', 'Condolence contribution, member bereavement', Money::kes(5_000), null, $by));
            }

            // Merry-go-round payout at month end.
            $this->at($month->day(min(28, $month->daysInMonth)), 90, fn () => $rotation->payout($rotation->nextSlot($this->chama), $treasurer, $month->day(min(28, $month->daysInMonth)), $by));

            // Loan housekeeping on the 1st: late penalties and default flags.
            if ($i > 0) {
                $this->at($month->day(1), 5, function () use ($loans, $month): void {
                    $loans->applyOverduePenalties($this->chama, $month->day(1));
                    $loans->flagDefaults($this->chama, $month->day(1));
                });
            }

            // M-Pesa statement upload for the last two months (the second of them twice, to show idempotency).
            if ($i >= 16) {
                $uploadDay = $last ? $this->today : $month->endOfMonth()->startOfDay();
                $this->at($uploadDay, 95, function () use ($mpesa, $month, $i, &$csvRows, $by, $last): void {
                    $rows = $csvRows[$i] ?? [];
                    if ($last) {
                        $rows = array_merge($rows, $this->unmatchedExamples($month));
                    }
                    $csv = "receipt,date,amount,phone,account_ref,payer_name\n".implode("\n", $rows)."\n";
                    $mpesa->import($this->chama, 'mpesa-statement-'.$month->format('Y-m').'.csv', $csv, $by);
                    if (! $last) {
                        $mpesa->import($this->chama, 'mpesa-statement-'.$month->format('Y-m').'-reupload.csv', $csv, $by);
                    }
                });
            }
        }

        $this->scheduleLoans($start, $loans, $treasurer, $chair, $secretary, $by);

        // Run history in date order (contributions before the payouts and loans that depend on them).
        usort($this->events, fn (array $a, array $b) => [$a[0]->timestamp, $a[1]] <=> [$b[0]->timestamp, $b[1]]);
        foreach ($this->events as [$date, , $action]) {
            if ($date->lessThanOrEqualTo($this->today)) {
                $action();
            }
        }

        $this->finishUp($rotation, $loans, $chair, $secretary, $by);
    }

    // ---------------------------------------------------------------------- setup

    private function createChamaAndMembers(CarbonImmutable $start): void
    {
        $this->chama = Chama::query()->create([
            'name' => "Tumaini Women's Chama",
            'currency' => 'KES',
            'contribution_cents' => 150_000,        // KES 1,500 a month
            'mgr_contribution_cents' => 50_000,     // KES 500 a month into the pot
            'contribution_due_day' => 10,
            'fine_grace_days' => 5,
            'late_fine_cents' => 20_000,            // KES 200
            'loan_interest_bps' => 500,             // 5% a month flat, until the rules change in month 9
            'loan_method' => LoanMethod::Flat,
            'loan_limit_multiple' => 3,
            'loan_max_term_months' => 12,
            'loan_penalty_bps' => 500,
            'loan_default_after_days' => 90,
            'approvals_required' => 2,
            'cycle_length_months' => 24,
            'cycle_started_on' => $start->toDateString(),
        ]);
        ChartOfAccounts::seed($this->chama);

        $password = Hash::make((string) config('chama.demo_password', 'demo-password'));
        $roles = [1 => Role::Chairperson, 2 => Role::Treasurer, 3 => Role::Secretary];

        foreach (self::NAMES as $i => $name) {
            $no = $i + 1;
            $slug = strtolower(str_replace(' ', '.', $name));
            $user = User::query()->create(['name' => $name, 'email' => "{$slug}@tumaini.example", 'password' => $password]);
            $member = Member::query()->create([
                'chama_id' => $this->chama->id,
                'user_id' => $user->id,
                'member_no' => $no,
                'name' => $name,
                'phone' => '+254700000'.str_pad((string) $no, 3, '0', STR_PAD_LEFT),
                'email' => $user->email,
                'role' => $roles[$no] ?? Role::Member,
                'joined_on' => $start->toDateString(),
                'active' => true,
            ]);
            $this->m[$no] = $member;
            if ($no === 2) {
                $this->treasurerUser = $user;
            }
        }
    }

    /** @return array<int, string> */
    private function reliability(): array
    {
        $out = [];
        foreach (range(1, 24) as $no) {
            $out[$no] = match (true) {
                in_array($no, [7, 13, 18, 20, 24], true) => 'poor',
                in_array($no, [4, 9, 11, 15, 16, 21, 22], true) => 'sometimes',
                default => 'reliable',
            };
        }

        return $out;
    }

    // ---------------------------------------------------------------------- loans

    private function scheduleLoans(CarbonImmutable $start, LoanService $loans, Member $treasurer, Member $chair, Member $secretary, User $by): void
    {
        $month = fn (int $i, int $day) => $start->addMonthsNoOverflow($i)->day($day);

        // Rules change by resolution in month 9: from then on loans are reducing-balance at 2% a month.
        $this->at($month(9, 12), 3, fn () => $this->chama->update(['loan_method' => LoanMethod::Reducing, 'loan_interest_bps' => 200]));

        // [borrower no, amount (KES), term, applied month, day, repayment profile, early settlement month]
        /** @var list<array{int, int, int, int, int, string, int|null}> $plans */
        $plans = [
            [5, 12_000, 6, 2, 14, 'on_time', null],
            [8, 20_000, 8, 4, 15, 'late_sometimes', 10],
            [12, 15_000, 6, 6, 13, 'late_sometimes', null],
            [3, 44_000, 12, 9, 14, 'on_time', null],
            [17, 25_000, 10, 10, 13, 'on_time', null],
            [9, 30_000, 8, 11, 16, 'late_sometimes', null],
            [6, 20_000, 6, 12, 12, 'on_time', null],
            [20, 12_000, 6, 13, 15, 'stops_after_1', null],
            [10, 35_000, 12, 14, 14, 'on_time', null],
        ];

        foreach ($plans as $k => [$no, $kes, $term, $appliedMonth, $day, $profile, $settleMonth]) {
            $applied = $month($appliedMonth, $day);
            $approvers = $no === 3 ? [$chair, $treasurer] : [$chair, $secretary];
            $holder = new \stdClass;

            $this->at($applied, 50 + $k, function () use ($loans, $no, $kes, $term, $applied, $approvers, $treasurer, $by, $holder): void {
                $loan = $loans->apply($this->chama, $this->m[$no], Money::kes($kes), $term, ['School fees', 'Stock for the shop', 'Medical bills', 'Dairy cow', 'Farm inputs', 'Rent deposit'][$no % 6], $applied);
                foreach ($approvers as $official) {
                    $loans->decide($loan, $official, true, 'Savings and record are good.');
                }
                $holder->loan = $loans->disburse($loan->refresh(), $treasurer, $applied->addDays(2), $by);
            });

            for ($n = 1; $n <= $term; $n++) {
                $due = $applied->addDays(2)->addMonthsNoOverflow($n);
                $offset = match ($profile) {
                    'on_time' => -mt_rand(0, 3),
                    'late_sometimes' => mt_rand(1, 100) <= 35 ? mt_rand(6, 25) : -mt_rand(0, 2),
                    default => -1,
                };
                if ($profile === 'stops_after_1' && $n > 1) {
                    break;
                }
                if ($settleMonth !== null && $due->greaterThan($month($settleMonth, 8))) {
                    break;
                }
                $payDate = $due->addDays($offset);
                $this->at($payDate, 60 + $k, function () use ($loans, $holder, $payDate, $by): void {
                    $loan = Loan::query()->with('installments')->findOrFail($holder->loan->id);
                    $next = $loan->nextInstallment();
                    if ($next !== null) {
                        $loans->repay($loan, $next->outstanding(), $payDate, 'mpesa', $this->receipt(), $by);
                    }
                });
            }

            if ($settleMonth !== null) {
                $this->at($month($settleMonth, 8), 70, fn () => $loans->settle(Loan::query()->findOrFail($holder->loan->id), $month($settleMonth, 8), 'mpesa', $this->receipt(), $by));
            }
        }
    }

    // ---------------------------------------------------------------------- tail

    private function finishUp(RotationService $rotation, LoanService $loans, Member $chair, Member $secretary, User $by): void
    {
        $today = $this->today;
        $loans->applyOverduePenalties($this->chama, $today);
        $loans->flagDefaults($this->chama, $today);

        // One application waiting for the secretary and treasurer, one approved and waiting to be paid out.
        $pending = $loans->apply($this->chama, $this->m[15], Money::kes(18_000), 6, 'Stock for the shop', $today->subDays(2));
        $loans->decide($pending, $chair, true, 'Within her limit.');

        $approved = $loans->apply($this->chama, $this->m[22], Money::kes(10_000), 4, 'School uniforms', $today->subDays(4));
        $loans->decide($approved, $chair, true);
        $loans->decide($approved, $secretary, true);

        // A merry-go-round swap request waiting for the chairperson.
        $slots = MgrSlot::query()->where('chama_id', $this->chama->id)->where('status', 'scheduled')->orderBy('position')->get();
        if ($slots->count() >= 4) {
            $mine = $slots[1];
            $theirs = $slots[3];
            $rotation->requestSwap($mine, $theirs, Member::query()->findOrFail($mine->member_id), 'Her child starts school that month.');
        }
    }

    // ---------------------------------------------------------------------- helpers

    private function at(CarbonImmutable $date, int $order, \Closure $action): void
    {
        $this->events[] = [$date, $order, $action];
    }

    private function receipt(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ0123456789';
        $out = 'S';
        for ($i = 0; $i < 9; $i++) {
            $out .= $chars[mt_rand(0, strlen($chars) - 1)];
        }

        return $out;
    }

    private function csvRow(Member $member, Money $amount, CarbonImmutable $date): string
    {
        $time = $date->setTime(mt_rand(6, 21), mt_rand(0, 59), mt_rand(0, 59))->format('Y-m-d H:i:s');
        $phone = match (mt_rand(0, 3)) {
            0 => '0'.substr((string) $member->phone, 4),
            1 => substr((string) $member->phone, 1),
            default => (string) $member->phone,
        };
        // Roughly one payer in four also quotes the reference; a few quote only the reference from another phone.
        $ref = mt_rand(1, 4) === 1 ? $member->reference() : '';

        return implode(',', [$this->receipt(), $time, number_format($amount->cents / 100, 2, '.', ''), $phone, $ref, $member->name]);
    }

    /** @return list<string> three payments the matcher cannot place on its own */
    private function unmatchedExamples(CarbonImmutable $month): array
    {
        $d = fn (int $day) => $month->day(min($day, $this->today->day))->setTime(10, 15, 0)->format('Y-m-d H:i:s');

        return [
            $this->receipt().",{$d(8)},1500.00,0711000111,SAVINGS,Wanjiru Kamau",       // spouse's phone, no member reference
            $this->receipt().",{$d(9)},1500.00,0722000222,,",                              // unknown number, nothing else
            $this->receipt().",{$d(6)},1500.00,0733000333,CHAMA-O12,Nyambura Omondi",    // typo in the reference
        ];
    }

    private function meeting(MeetingService $meetings, Member $secretary, CarbonImmutable $date, int $i): void
    {
        $attendance = [];
        foreach ($this->m as $no => $member) {
            $r = mt_rand(1, 100);
            $attendance[$member->id] = $r <= 84 ? Attendance::Present : ($r <= 94 ? Attendance::Apology : Attendance::Absent);
        }

        $resolutions = match ($i) {
            0 => [['text' => 'Monthly savings fixed at KES 1,500, due by the 10th.', 'outcome' => ResolutionOutcome::Passed], ['text' => 'Merry-go-round contribution of KES 500 a month, order drawn by lot.', 'outcome' => ResolutionOutcome::Passed]],
            2 => [['text' => 'Late contribution fine to be KES 200 after a 5-day grace period.', 'outcome' => ResolutionOutcome::Passed]],
            8 => [['text' => 'From next month, new loans are charged 2% a month on the reducing balance instead of 5% flat.', 'outcome' => ResolutionOutcome::Passed], ['text' => 'Two officials must approve every loan; nobody approves their own.', 'outcome' => ResolutionOutcome::Passed]],
            11 => [['text' => 'Raise the borrowing limit to 4 times savings.', 'outcome' => ResolutionOutcome::Failed]],
            14 => [['text' => 'Visit members in arrears before the next meeting.', 'outcome' => ResolutionOutcome::Passed], ['text' => 'Review the share-out date at the next AGM.', 'outcome' => ResolutionOutcome::Deferred]],
            default => [],
        };

        $notes = [
            'Opened with a prayer. Minutes of the last meeting read and adopted. Treasurer read the cashbook; no questions. Merry-go-round pot handed over at the end of the month. AOB: next meeting at the same venue.',
            'Quorum confirmed. Treasurer reported contributions received and the fines applied. Loan applications discussed and decided by the officials. Members reminded to quote their CHAMA reference on M-Pesa.',
            'Apologies noted. Cashbook read and agreed with the M-Pesa statement. Welfare matters discussed. Meeting closed with tea.',
        ];

        $meetings->record($this->chama, $secretary, $date, 'Monthly meeting, '.$date->format('F Y'), "Chairperson's home, Kasarani", $notes[$i % 3], $attendance, $resolutions);
    }
}
