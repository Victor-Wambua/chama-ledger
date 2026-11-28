<?php

declare(strict_types=1);

/**
 * Keeps the browser demo honest. The demo (demo/) is a JavaScript port of the domain logic;
 * this test runs the REAL PHP services over the same inputs and compares the results with
 * demo/test/vectors.json, which the JavaScript test suite runs the port against.
 *
 * If the PHP behaviour changes, this test fails until the vectors are regenerated:
 *
 *     WRITE_DEMO_VECTORS=1 vendor/bin/pest tests/Feature/DemoParityTest.php
 *
 * and the demo port is updated so `npm test` in demo/ passes again.
 */

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\ContributionKind;
use App\Enums\LoanMethod;
use App\Enums\Role;
use App\Enums\SlotStatus;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Loans\LoanRuleViolation;
use App\Loans\LoanScheduleCalculator;
use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MgrSlot;
use App\Models\MgrSwapRequest;
use App\Models\MpesaTransaction;
use App\Models\PaymentRequest;
use App\Mpesa\Gateway\GatewayPayment;
use App\Mpesa\MemberMatcher;
use App\Mpesa\MpesaImportService;
use App\Mpesa\PaymentRequestService;
use App\Mpesa\StatementParser;
use App\Rotation\RotationException;
use App\Rotation\RotationService;
use App\Support\Money;
use App\Support\Phone;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

const DEMO_DIR = __DIR__.'/../../demo/test';

/** @return array<string, mixed> */
function demoMoneyVectors(): array
{
    $parse = [];
    foreach (['1500', '1,500.50', 'KES 1,500.5', 'kes 20', 'KSh 3,000', 'KSHS 100', '0.07', '19.99', '-20', '1.234', 'abc', '', '1..5', '1,5,0.0.0', ' 42 ', '007', '1 000.5', '.5', '5.'] as $in) {
        try {
            $parse[] = [$in, Money::parse($in)->cents];
        } catch (InvalidArgumentException $e) {
            $parse[] = [$in, null, $e->getMessage()];
        }
    }

    $format = [];
    foreach ([0, 5, 99, 100, 150_000, 123_456_789, -2_000, -5, 100_000_000_00] as $c) {
        $format[] = [$c, Money::cents($c)->format(), Money::cents($c)->format(false)];
    }

    $bps = [];
    foreach ([[100_000, 1_000], [1_005, 1_000], [1_004, 1_000], [333, 250], [-1_005, 1_000], [0, 500], [99_999_999, 2_500], [1, 5_000], [1, 4_999], [-1, 5_000]] as [$c, $b]) {
        $bps[] = [$c, $b, Money::cents($c)->bps($b)->cents];
    }

    $rounded = [];
    foreach ([[7, 2], [-7, 2], [7, -2], [-7, -2], [5, 10], [4, 10], [-5, 10], [0, 3], [1_000_000_005, 10_000]] as [$n, $d]) {
        $rounded[] = [$n, $d, Money::roundedDivide($n, $d)];
    }

    $split = [];
    foreach ([[100_000, 3], [1, 3], [0, 4], [100_001, 7], [5, 1], [-100, 3]] as [$c, $p]) {
        $split[] = [$c, $p, array_map(fn (Money $m) => $m->cents, Money::cents($c)->split($p))];
    }

    $allocate = [];
    mt_srand(7);
    $cases = [[100, [1, 1, 1]], [0, [1, 2]], [7, [0, 1]], [1, [1, 1]]];
    for ($i = 0; $i < 300; $i++) {
        $ratios = array_map(fn () => mt_rand(0, 40), range(1, mt_rand(1, 9)));
        if (array_sum($ratios) > 0) {
            $cases[] = [mt_rand(0, 5_000_000), $ratios];
        }
    }
    foreach ($cases as [$c, $r]) {
        $allocate[] = [$c, $r, array_map(fn (Money $m) => $m->cents, Money::cents($c)->allocate($r))];
    }
    mt_srand();

    return compact('parse', 'format', 'bps', 'rounded', 'split', 'allocate');
}

/** @return array<string, mixed> */
function demoPhoneVectors(): array
{
    $out = [];
    foreach (['0700 000 001', '0700000001', '700000001', '254700000001', '+254 700 000 001', '+254-700-000-001', '0110 000 001', '020 123 4567', '12345', '', '+44 7700 900123', '0800000001', '0100000000', '254 111 222 333', '0712 345 678 9', 'tel: 0722-000-111'] as $raw) {
        $n = Phone::normalise($raw);
        $out[] = [$raw, $n, Phone::display($n)];
    }
    $out[] = [null, null, ''];

    return $out;
}

/** @return list<array<string, mixed>> */
function demoScheduleVectors(): array
{
    $calc = new LoanScheduleCalculator;
    $out = [];
    $add = function (int $principal, string $method, int $bps, int $months, string $on) use ($calc, &$out): void {
        $rows = array_map(fn ($r) => [$r->number, $r->dueOn->toDateString(), $r->principal->cents, $r->interest->cents], $calc->generate(Money::cents($principal), LoanMethod::from($method), $bps, $months, CarbonImmutable::parse($on)));
        $out[] = ['principal' => $principal, 'method' => $method, 'bps' => $bps, 'months' => $months, 'on' => $on, 'rows' => $rows];
    };

    $add(1_000_000, 'flat', 1_000, 3, '2026-01-15');
    $add(100_001, 'flat', 250, 3, '2026-01-15');
    $add(1_000_000, 'reducing', 1_000, 3, '2026-01-15');
    $add(1_200_000, 'reducing', 200, 12, '2026-01-31');
    $add(100_000, 'reducing', 0, 3, '2026-01-15');
    $add(500_000, 'flat', 500, 1, '2026-01-15');
    $add(500_000, 'reducing', 500, 1, '2026-01-15');
    $add(300_000, 'flat', 100, 3, '2026-01-31');
    $add(300_000, 'flat', 100, 14, '2026-12-31');
    $add(12_345_678, 'reducing', 175, 24, '2026-02-28');

    // The same generator the Pest suite uses for its randomised schedule test, with a spread of start dates.
    mt_srand(2026);
    $days = ['2026-01-15', '2026-01-31', '2026-03-31', '2026-08-30', '2026-12-31', '2028-02-29'];
    for ($i = 0; $i < 400; $i++) {
        $principal = mt_rand(1_00, 50_000_000);
        $months = mt_rand(1, 36);
        $bps = mt_rand(0, 2_500);
        $method = mt_rand(0, 1) ? 'flat' : 'reducing';
        $add($principal, $method, $bps, $months, $days[$i % count($days)]);
    }
    mt_srand();

    return $out;
}

/** @return list<array<string, mixed>> */
function demoParserVectors(): array
{
    $csvs = [
        "receipt,date,amount,phone,account_ref,payer_name\nSAA1B2C3D4,2026-03-02 09:15:00,1000.00,0700 000 001,,Wanjiru Test\nSAA1B2C3D5,2026-03-03 18:40:12,1000,254700000002,CHAMA-002,Achieng Demo\nSAA1B2C3D8,2026-03-06,2500.50,,CHAMA 004,\n",
        "\xEF\xBB\xBFReceipt,DATE,Amount,Phone,Account_Ref,Payer_Name\n\nabc123xyz9,06/03/2026 14:30,\"1,250.50\",+254 700 000 001,CHAMA-001,\n",
        "receipt,date,amount,phone,account_ref\nGOOD123456,2026-03-01,100,0700000001,\nbad,2026-03-01,100,,\nGOOD123457,31/02/2026,100,,\nGOOD123458,2026-03-01,-5,,\nGOOD123459,2026-03-01,1.234,,\n",
        "date,amount\n2026-01-01,100\n",
        '',
        "\n\n",
        "receipt,date,amount\nAAAAAA,2026-1-5,100\nBBBBBB,2026-01-05 25:00,100\nCCCCCC,2026-01-05 23:59:59,100\nDDDDDD,05/01/2026 07:05,100\nEEEEEE,2026-02-29,100\nFFFFFF,2028-02-29,100\nGGGGGG,,100\nHHHHHH,2026-01-05,\n",
        "receipt,date,amount,phone,account_ref,payer_name\nQUOTE00001,2026-03-09 08:00,750,,\"CHAMA-003\",\"Baraka, \"\"BJ\"\" Sample\"\nQUOTE00002,2026-03-09 08:01,300,0722222222,\"CHAMA\n-004\",\n",
        "receipt,date,amount,phone\nshort,2026-01-01,100,\nabc12345,2026-01-01,KES 1,500,0700000001\nabc123456789012345678,2026-01-01,100,\nabc123456789012345678901,2026-01-01,100,\n",
        "receipt,date,amount,payer_name\nNAMEROW001,2026-01-01,100,".str_repeat('x', 130)."\n",
    ];

    $out = [];
    foreach ($csvs as $csv) {
        try {
            $p = (new StatementParser)->parse($csv);
            $out[] = ['csv' => $csv, 'rows' => array_map(fn ($r) => [$r->line, $r->receipt, $r->paidAt->toDateTimeString(), $r->amount->cents, $r->phone, $r->accountRef, $r->payerName], $p->rows), 'errors' => $p->errors, 'total' => $p->totalLines];
        } catch (InvalidArgumentException $e) {
            $out[] = ['csv' => $csv, 'error' => $e->getMessage()];
        }
    }

    return $out;
}

/** @return list<array<string, mixed>> */
function demoSimilarVectors(): array
{
    $pairs = [['wanjiru tst', 'test wanjiru'], ['achieng demo', 'achieng demo'], ['baraka sample', 'baraka'], ['abc', 'xyz'], ['', ''], ['a', ''], ['njeri mutua', 'mutua njeri'], ['kerubo mugo', 'mugo kerubo'], ['world', 'word'], ['phpmyadmin', 'phpmysql'], ['wambui mwangi', 'mwangi wambui'], ['cherono simiyu', 'simiyu cheruiyot'], ['é', 'e']];
    $out = [];
    foreach ($pairs as [$a, $b]) {
        similar_text($a, $b, $percent);
        $out[] = [$a, $b, round($percent, 6)];
    }

    return $out;
}

/** @param array<string, mixed> $sc @return array<string, mixed> */
function demoRunScenario(array $sc): array
{
    Carbon::setTestNow($sc['now']);
    $chama = Chama::factory()->create(array_merge(['cycle_started_on' => '2026-01-01'], $sc['chama']));
    /** @var array<int, Member> $members */
    $members = [];
    foreach ($sc['members'] as $m) {
        $members[$m['no']] = Member::factory()->for($chama)->create([
            'member_no' => $m['no'], 'name' => $m['name'], 'phone' => $m['phone'], 'role' => Role::from($m['role']),
            'joined_on' => $m['joined_on'], 'active' => $m['active'],
        ]);
    }

    $contributions = app(ContributionService::class);
    $loans = app(LoanService::class);
    $rotation = app(RotationService::class);
    $mpesa = app(MpesaImportService::class);
    $matcher = app(MemberMatcher::class);
    $prompts = app(PaymentRequestService::class);
    /** @var array<string, PaymentRequest> $requests */
    $requests = [];
    /** @var array<string, Loan> $loanByLabel */
    $loanByLabel = [];
    $contributionAt = [];
    $swaps = [];
    $results = [];

    $noOf = fn (?int $id): ?int => $id === null ? null : (int) $members[array_search($id, array_map(fn (Member $m) => $m->id, $members), true)]->member_no;
    $loanKey = function (Loan $l) use (&$loanByLabel): string {
        return (string) array_search((int) $l->id, array_map(fn (Loan $x) => (int) $x->id, $loanByLabel), true);
    };

    foreach ($sc['steps'] as $index => $s) {
        try {
            $day = fn (string $d) => CarbonImmutable::parse($d);
            $result = match ($s['op']) {
                'contribute' => (function () use ($s, $index, $contributions, $chama, $members, $day, &$contributionAt) {
                    $rows = $contributions->record(
                        $chama, $members[$s['member']], Money::parse($s['amount']), $day($s['date']),
                        ContributionKind::from($s['kind'] ?? 'savings'), $s['method'] ?? 'cash', $s['reference'] ?? null, $s['period'] ?? null,
                    );
                    $contributionAt[$index] = $rows->first();

                    return ['splits' => $rows->map(fn (Contribution $c) => [$c->period, (int) $c->amount_cents])->values()->all()];
                })(),
                'voidContribution' => (function () use ($s, $contributions, &$contributionAt) {
                    $contributions->void($contributionAt[$s['ref']]->fresh(), $s['reason']);

                    return 'voided';
                })(),
                'available' => $loans->availableToBorrow($chama, $members[$s['member']])->cents,
                'loanApply' => (function () use ($s, $loans, $chama, $members, $day, &$loanByLabel) {
                    $loan = $loans->apply($chama, $members[$s['member']], Money::parse($s['amount']), $s['term'], $s['purpose'] ?? null, $day($s['date']));
                    $loanByLabel[$s['id']] = $loan;

                    return ['status' => $loan->status->value];
                })(),
                'loanDecide' => ['status' => $loans->decide($loanByLabel[$s['loan']], $members[$s['official']], $s['approve'])->status->value],
                'loanDisburse' => ['status' => $loans->disburse($loanByLabel[$s['loan']], $members[$s['treasurer']], $day($s['date']))->status->value],
                'loanRepay' => (function () use ($s, $loans, $loanByLabel, $day) {
                    $r = $loans->repay($loanByLabel[$s['loan']], Money::parse($s['amount']), $day($s['date']));

                    return ['penalty' => (int) $r->penalty_cents, 'interest' => (int) $r->interest_cents, 'principal' => (int) $r->principal_cents];
                })(),
                'loanSettle' => (function () use ($s, $loans, $loanByLabel, $day) {
                    $r = $loans->settle($loanByLabel[$s['loan']], $day($s['date']));

                    return ['amount' => (int) $r->amount_cents, 'penalty' => (int) $r->penalty_cents, 'interest' => (int) $r->interest_cents, 'principal' => (int) $r->principal_cents];
                })(),
                'loanQuote' => $loans->settlementQuote($loanByLabel[$s['loan']]->fresh(), $day($s['date']))->cents,
                'loanChecks' => (function () use ($s, $loans, $chama, $day, $loanKey) {
                    $penalised = $loans->applyOverduePenalties($chama, $day($s['date']));
                    $flagged = array_map($loanKey, $loans->flagDefaults($chama, $day($s['date'])));

                    return ['penalised' => $penalised, 'flagged' => $flagged];
                })(),
                'rotationGenerate' => $rotation->generate($chama, $day($s['firstMonth']), $s['seed'])->map(fn (MgrSlot $x) => $noOf($x->member_id))->values()->all(),
                'payout' => (function () use ($s, $rotation, $chama, $members, $day, $noOf) {
                    $slot = $rotation->payout($rotation->nextSlot($chama), $members[$s['treasurer']], $day($s['date']));

                    return ['memberNo' => $noOf($slot->member_id), 'paid' => (int) $slot->paid_cents];
                })(),
                'swapRequest' => (function () use ($s, $rotation, $chama, $members, &$swaps) {
                    $mine = MgrSlot::query()->where('chama_id', $chama->id)->where('member_id', $members[$s['a']]->id)->first();
                    $theirs = MgrSlot::query()->where('chama_id', $chama->id)->where('member_id', $members[$s['b']]->id)->first();
                    $swap = $rotation->requestSwap($mine, $theirs, $members[$s['requester']], $s['reason'] ?? null);
                    $swaps[] = $swap;

                    return ['status' => $swap->status->value];
                })(),
                'swapDecide' => ['status' => $rotation->decideSwap($swaps[$s['index']]->fresh(), $members[$s['chair']], $s['approve'])->status->value],
                'import' => (function () use ($s, $mpesa, $chama) {
                    $imp = $mpesa->import($chama, 'statement.csv', $s['csv']);

                    return ['total' => (int) $imp->rows_total, 'new' => (int) $imp->rows_new, 'duplicate' => (int) $imp->rows_duplicate, 'matched' => (int) $imp->rows_matched, 'invalid' => (int) $imp->rows_invalid, 'errors' => $imp->errors];
                })(),
                'resolve' => (function () use ($s, $mpesa, $chama, $members) {
                    $tx = $mpesa->resolve(MpesaTransaction::query()->where('chama_id', $chama->id)->where('receipt', $s['receipt'])->firstOrFail(), $members[$s['member']]);

                    return ['status' => $tx->status->value, 'method' => $tx->match_method];
                })(),
                'ignore' => ['status' => $mpesa->ignore(MpesaTransaction::query()->where('chama_id', $chama->id)->where('receipt', $s['receipt'])->firstOrFail(), $s['reason'])->status->value],
                'suggest' => array_map(fn (array $x) => [(int) $x['member']->member_no, $x['score']], $matcher->suggest($chama, $s['name'])),
                'match' => (function () use ($s, $matcher, $chama) {
                    $r = $matcher->match($chama, $s['phone'], $s['ref']);

                    return ['member' => $r->member === null ? null : (int) $r->member->member_no, 'method' => $r->method, 'note' => $r->note];
                })(),
                'promptOpen' => (function () use ($s, $prompts, $chama, $members, &$requests) {
                    $pr = $prompts->open($chama, $members[$s['member']], Money::parse($s['amount']), $s['period'] ?? null);
                    $requests[$s['id']] = $pr;

                    return ['status' => $pr->status->value];
                })(),
                'promptPay' => (function () use ($s, $prompts, &$requests) {
                    $pr = $requests[$s['request']]->fresh();
                    $p = $s['payment'];
                    $out = $prompts->apply($pr, new GatewayPayment(
                        id: $p['id'], reference: $p['reference'] ?? (string) $pr->reference, amountKes: $p['amountKes'] ?? intdiv((int) $pr->amount_cents, 100),
                        status: $p['status'], receipt: $p['receipt'] ?? null, phoneMasked: '2547****001', flags: $p['flags'] ?? [],
                        updatedAt: $p['updatedAt'] ?? '2026-03-10T09:00:20.000Z',
                    ));

                    return ['kind' => $out->kind, 'reason' => $out->reason, 'splits' => $out->splits, 'status' => $pr->fresh()->status->value];
                })(),
                'promptDismiss' => ['status' => $prompts->dismiss($requests[$s['request']]->fresh(), $s['reason'])->status->value],
                default => throw new RuntimeException("Unknown op {$s['op']}"),
            };
            $results[] = ['ok' => $result];
        } catch (LedgerException|LoanRuleViolation|RotationException|InvalidArgumentException $e) {
            $type = preg_replace('/Exception$/', '', (new ReflectionClass($e))->getShortName());
            $results[] = ['error' => ['type' => $type, 'message' => $e->getMessage()]];
        }
    }

    $ledger = app(LedgerService::class);
    $tb = $ledger->trialBalance($chama);
    $entries = JournalEntry::query()->where('chama_id', $chama->id)->orderBy('id')->get();
    $ordinal = [];
    foreach ($entries as $i => $e) {
        $ordinal[$e->id] = $i + 1;
    }
    $codes = DB::table('accounts')->where('chama_id', $chama->id)->pluck('code', 'id');
    $byNo = function (array $balances) use ($noOf): array|object {
        $out = [];
        foreach ($balances as $id => $money) {
            $out[(string) $noOf((int) $id)] = $money->cents;
        }
        ksort($out, SORT_NUMERIC);

        return $out === [] ? (object) [] : $out;
    };

    $final = [
        'trial' => array_map(fn (array $r) => [$r['code'], $r['debit']->cents, $r['credit']->cents], $tb->rows),
        'balanced' => $tb->isBalanced(),
        'verify' => $ledger->verify($chama),
        'journal' => $entries->map(fn (JournalEntry $e) => [
            'date' => substr((string) $e->getRawOriginal('entry_date'), 0, 10),
            'description' => preg_replace_callback('/#(\d+)/', fn (array $m) => '#'.$ordinal[(int) $m[1]], $e->description),
            'reverses' => $e->reverses_entry_id === null ? null : $ordinal[$e->reverses_entry_id],
            'lines' => JournalLine::query()->where('journal_entry_id', $e->id)->orderBy('id')->get()->map(fn (JournalLine $l) => [
                $codes[$l->account_id], $noOf($l->member_id), (int) $l->debit_cents, (int) $l->credit_cents, $l->memo,
            ])->all(),
        ])->all(),
        'savings' => $byNo($ledger->memberBalances($chama, AccountCode::MemberSavings)),
        'loansReceivable' => $byNo($ledger->memberBalances($chama, AccountCode::LoansReceivable)),
        'pot' => $byNo($ledger->memberBalances($chama, AccountCode::MerryGoRoundPot)),
        'loans' => Loan::query()->with(['installments', 'repayments', 'approvals'])->where('chama_id', $chama->id)->orderBy('id')->get()->map(fn (Loan $l) => [
            'member' => $noOf($l->member_id), 'status' => $l->status->value, 'principal' => (int) $l->principal_cents, 'method' => $l->method->value, 'term' => (int) $l->term_months,
            'approvals' => $l->approvals->map(fn ($a) => [$noOf($a->member_id), $a->decision])->all(),
            'installments' => $l->installments->map(fn ($i) => [(int) $i->number, $i->due_on->toDateString(), (int) $i->principal_cents, (int) $i->interest_cents, (int) $i->penalty_cents, (int) $i->principal_paid_cents, (int) $i->interest_paid_cents, (int) $i->penalty_paid_cents])->all(),
            'repayments' => $l->repayments->map(fn ($r) => [(int) $r->amount_cents, (int) $r->penalty_cents, (int) $r->interest_cents, (int) $r->principal_cents, (bool) $r->is_settlement])->all(),
        ])->all(),
        'slots' => MgrSlot::query()->where('chama_id', $chama->id)->orderBy('position')->get()->map(fn (MgrSlot $s) => [
            (int) $s->position, $noOf($s->member_id), $s->payout_month->toDateString(), $s->status->value, $s->status === SlotStatus::Paid ? (int) $s->paid_cents : null,
        ])->all(),
        'swaps' => MgrSwapRequest::query()->where('chama_id', $chama->id)->orderBy('id')->get()->map(fn (MgrSwapRequest $s) => [$s->status->value, $noOf($s->requested_by)])->all(),
        'mpesa' => MpesaTransaction::query()->where('chama_id', $chama->id)->orderBy('id')->get()->map(fn (MpesaTransaction $t) => [
            $t->receipt, $t->status->value, $t->match_method, $noOf($t->member_id), (int) $t->amount_cents, $t->note,
        ])->all(),
        'contributions' => Contribution::query()->where('chama_id', $chama->id)->orderBy('id')->get()->map(fn (Contribution $c) => [
            $noOf($c->member_id), $c->kind->value, $c->period, (int) $c->amount_cents, $c->voided_at !== null,
        ])->all(),
        'paymentRequests' => PaymentRequest::query()->where('chama_id', $chama->id)->orderBy('id')->get()->map(fn (PaymentRequest $r) => [
            $noOf($r->member_id), (int) $r->amount_cents, $r->period, $r->status->value, $r->gateway_receipt, $r->review_reason,
        ])->all(),
    ];

    Carbon::setTestNow();

    return ['steps' => $results, 'final' => $final];
}

/** @return array<string, mixed> */
function demoShuffleVectors(): array
{
    $out = [];
    foreach ([5, 12, 24] as $n) {
        $chama = Chama::factory()->create();
        for ($i = 1; $i <= $n; $i++) {
            Member::factory()->for($chama)->create(['member_no' => $i]);
        }
        $nos = fn () => MgrSlot::query()->where('chama_id', $chama->id)->orderBy('position')->get()
            ->map(fn (MgrSlot $s) => (int) Member::query()->findOrFail($s->member_id)->member_no)->all();
        foreach ([1, 7, 42, 99, 2026, 20260101, 123456789, 2_000_000_000] as $seed) {
            app(RotationService::class)->generate($chama, CarbonImmutable::parse('2026-01-01'), $seed);
            $out[] = ['n' => $n, 'seed' => $seed, 'order' => $nos()];
        }
    }

    return $out;
}

it('keeps the browser demo vectors identical to what the real PHP services produce', function () {
    $scenarios = json_decode((string) file_get_contents(DEMO_DIR.'/scenarios.json'), true, flags: JSON_THROW_ON_ERROR);

    $vectors = [
        'about' => 'Generated by tests/Feature/DemoParityTest.php from the real PHP code. Do not edit by hand.',
        'money' => demoMoneyVectors(),
        'phone' => demoPhoneVectors(),
        'schedule' => demoScheduleVectors(),
        'parser' => demoParserVectors(),
        'similar' => demoSimilarVectors(),
        'shuffle' => demoShuffleVectors(),
        'scenarios' => array_map(fn (array $sc) => ['name' => $sc['name'], 'result' => demoRunScenario($sc)], $scenarios),
    ];
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    // One line per vector keeps the file diffable without pretty-printing it to several megabytes.
    $sections = [];
    foreach ($vectors as $key => $value) {
        $sections[] = is_array($value) && array_is_list($value)
            ? json_encode($key).": [\n".implode(",\n", array_map(fn ($v) => json_encode($v, $flags), $value))."\n]"
            : json_encode($key).': '.json_encode($value, $flags);
    }
    $json = "{\n".implode(",\n", $sections)."\n}\n";

    if (getenv('WRITE_DEMO_VECTORS') === '1') {
        file_put_contents(DEMO_DIR.'/vectors.json', $json);
    }

    expect($json)->toBe((string) file_get_contents(DEMO_DIR.'/vectors.json'));
});
