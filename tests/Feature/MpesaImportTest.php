<?php

declare(strict_types=1);

use App\Enums\AccountCode;
use App\Enums\MpesaStatus;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Member;
use App\Models\MpesaTransaction;
use App\Mpesa\MemberMatcher;
use App\Mpesa\MpesaImportService;
use App\Mpesa\StatementParser;

const STATEMENT = <<<'CSV'
receipt,date,amount,phone,account_ref,payer_name
SAA1B2C3D4,2026-03-02 09:15:00,1000.00,0700 000 001,,Wanjiru Test
SAA1B2C3D5,2026-03-03 18:40:12,1000,254700000002,CHAMA-002,Achieng Demo
SAA1B2C3D6,2026-03-04 07:05:00,1000,0799999999,CHAMA-003,Someone Else
SAA1B2C3D7,2026-03-05 12:00:00,500,0711111111,sav,Wanjiru Tst
SAA1B2C3D8,2026-03-06,2500.50,,CHAMA 004,
CSV;

beforeEach(function () {
    $this->chama = Chama::factory()->create(['cycle_started_on' => '2026-03-01']);
    foreach ([1 => '0700000001', 2 => '0700000002', 3 => '0700000003', 4 => '0700000004'] as $no => $phone) {
        Member::factory()->for($this->chama)->create(['member_no' => $no, 'name' => ['', 'Wanjiru Test', 'Achieng Demo', 'Baraka Sample', 'Kamau Example'][$no], 'phone' => '+254'.substr($phone, 1)]);
    }
    $this->svc = app(MpesaImportService::class);
    $this->ledger = app(LedgerService::class);
});

it('parses the documented format, tolerating header case, BOM, blank lines and both date styles', function () {
    $csv = "\xEF\xBB\xBFReceipt,DATE,Amount,Phone,Account_Ref,Payer_Name\n\nabc123xyz9,06/03/2026 14:30,\"1,250.50\",+254 700 000 001,CHAMA-001,\n";

    $parsed = (new StatementParser)->parse($csv);

    expect($parsed->errors)->toBe([])
        ->and($parsed->rows)->toHaveCount(1)
        ->and($parsed->rows[0]->receipt)->toBe('ABC123XYZ9')
        ->and($parsed->rows[0]->amount->cents)->toBe(125_050)
        ->and($parsed->rows[0]->paidAt->toDateTimeString())->toBe('2026-03-06 14:30:00')
        ->and($parsed->rows[0]->phone)->toBe('+254700000001');
});

it('reports bad lines without failing the whole file', function () {
    $csv = "receipt,date,amount,phone,account_ref\nGOOD123456,2026-03-01,100,0700000001,\nbad,2026-03-01,100,,\nGOOD123457,31/02/2026,100,,\nGOOD123458,2026-03-01,-5,,\nGOOD123459,2026-03-01,1.234,,\n";

    $parsed = (new StatementParser)->parse($csv);

    expect($parsed->rows)->toHaveCount(1)
        ->and($parsed->errors)->toHaveCount(4)
        ->and($parsed->errors[0])->toContain('Line 3')
        ->and($parsed->totalLines)->toBe(5);
});

it('refuses a file without the required columns', function () {
    (new StatementParser)->parse("date,amount\n2026-01-01,100\n");
})->throws(InvalidArgumentException::class, 'Missing column');

it('matches by phone, then by account reference, and queues the rest', function () {
    $import = $this->svc->import($this->chama, 'march.csv', STATEMENT);
    $byReceipt = MpesaTransaction::query()->get()->keyBy('receipt');

    expect($import->rows_total)->toBe(5)->and($import->rows_new)->toBe(5)->and($import->rows_matched)->toBe(4)
        ->and($byReceipt['SAA1B2C3D4']->match_method)->toBe('phone')
        ->and($byReceipt['SAA1B2C3D5']->match_method)->toBe('phone')            // phone and reference agree
        ->and($byReceipt['SAA1B2C3D6']->status)->toBe(MpesaStatus::Matched)     // unknown phone, reference CHAMA-003
        ->and($byReceipt['SAA1B2C3D6']->match_method)->toBe('account_ref')
        ->and($byReceipt['SAA1B2C3D7']->status)->toBe(MpesaStatus::Unmatched)   // nothing to go on
        ->and($byReceipt['SAA1B2C3D8']->match_method)->toBe('account_ref')      // "CHAMA 004" with a space
        ->and($byReceipt['SAA1B2C3D8']->amount_cents)->toBe(250_050);
});

it('books every payment to the ledger once: matched to savings, unmatched to unidentified receipts', function () {
    $this->svc->import($this->chama, 'march.csv', STATEMENT);

    expect($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(100_000 + 100_000 + 100_000 + 50_000 + 250_050) // KES 6,000.50
        ->and($this->ledger->balance($this->chama, AccountCode::MemberSavings)->cents)->toBe(550_050)
        ->and($this->ledger->balance($this->chama, AccountCode::UnidentifiedReceipts)->cents)->toBe(50_000)
        ->and(Contribution::query()->where('method', 'mpesa')->whereNotNull('mpesa_transaction_id')->count())->toBe(4)
        ->and($this->ledger->verify($this->chama))->toBe([]);
});

it('is idempotent: uploading the same statement again changes nothing', function () {
    $this->svc->import($this->chama, 'march.csv', STATEMENT);
    $cash = $this->ledger->balance($this->chama, AccountCode::Cash)->cents;

    $again = $this->svc->import($this->chama, 'march-again.csv', STATEMENT);

    expect($again->rows_new)->toBe(0)->and($again->rows_duplicate)->toBe(5)
        ->and(MpesaTransaction::query()->count())->toBe(5)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe($cash);
});

it('is idempotent across overlapping statements and repeated receipts inside one file', function () {
    $first = "receipt,date,amount,phone\nOVR0000001,2026-03-01,100,0700000001\nOVR0000002,2026-03-02,100,0700000001\n";
    $second = "receipt,date,amount,phone\nOVR0000002,2026-03-02,100,0700000001\nOVR0000003,2026-03-03,100,0700000001\nOVR0000003,2026-03-03,100,0700000001\n";

    $this->svc->import($this->chama, 'a.csv', $first);
    $b = $this->svc->import($this->chama, 'b.csv', $second);

    expect($b->rows_new)->toBe(1)->and($b->rows_duplicate)->toBe(2)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(30_000);
});

it('treats the same receipt number in two different chamas as two different payments', function () {
    $other = Chama::factory()->create();
    $csv = "receipt,date,amount\nSHARED0001,2026-03-01,100\n";

    $this->svc->import($this->chama, 'a.csv', $csv);
    $this->svc->import($other, 'a.csv', $csv);

    expect(MpesaTransaction::query()->count())->toBe(2);
});

it('does not guess when a phone is shared or phone and reference disagree', function () {
    Member::factory()->for($this->chama)->create(['member_no' => 9, 'name' => 'Twin Phone', 'phone' => '+254700000001']);
    $matcher = app(MemberMatcher::class);

    expect($matcher->match($this->chama, '0700000001', null)->isMatch())->toBeFalse()
        ->and($matcher->match($this->chama, '0700000001', null)->note)->toContain('more than one member')
        ->and($matcher->match($this->chama, '0700000002', 'CHAMA-003')->isMatch())->toBeFalse()
        ->and($matcher->match($this->chama, '0700000002', 'CHAMA-003')->note)->toContain('Achieng Demo');
});

it('understands the reference convention loosely but never matches arbitrary text', function (string $ref, bool $matches) {
    expect(app(MemberMatcher::class)->match($this->chama, null, $ref)->isMatch())->toBe($matches);
})->with([
    ['CHAMA-001', true], ['chama-1', true], ['Chama 001', true], ['CHAMA_001', true], ['CHAMA001', true],
    ['CHAMA-099', false], ['SAVINGS', false], ['CHAMA-001 rent', false], ['', false],
]);

it('suggests members from the payer name but never books on a name alone', function () {
    $this->svc->import($this->chama, 'march.csv', STATEMENT);
    $tx = MpesaTransaction::query()->where('receipt', 'SAA1B2C3D7')->first();   // payer "Wanjiru Tst"

    $suggestions = app(MemberMatcher::class)->suggest($this->chama, $tx->payer_name);

    expect($suggestions[0]['member']->name)->toBe('Wanjiru Test')
        ->and($tx->status)->toBe(MpesaStatus::Unmatched);
});

it('lets a person resolve an unmatched payment: the cash moves from unidentified receipts to the member', function () {
    $this->svc->import($this->chama, 'march.csv', STATEMENT);
    $tx = MpesaTransaction::query()->where('receipt', 'SAA1B2C3D7')->first();
    $wanjiru = Member::query()->where('name', 'Wanjiru Test')->first();

    $this->svc->resolve($tx, $wanjiru);

    expect($tx->fresh()->status)->toBe(MpesaStatus::Matched)
        ->and($tx->fresh()->match_method)->toBe('manual')
        ->and($this->ledger->balance($this->chama, AccountCode::UnidentifiedReceipts)->cents)->toBe(0)
        ->and($this->ledger->balance($this->chama, AccountCode::MemberSavings, $wanjiru->id)->cents)->toBe(100_000 + 50_000)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(600_050)   // cash unchanged by resolving
        ->and(fn () => $this->svc->resolve($tx->fresh(), $wanjiru))->toThrow(LedgerException::class);
});

it('can set a payment aside, leaving the money visible as unidentified', function () {
    $this->svc->import($this->chama, 'march.csv', STATEMENT);
    $tx = MpesaTransaction::query()->where('receipt', 'SAA1B2C3D7')->first();

    $this->svc->ignore($tx, 'Wrong paybill, refund to payer');

    expect($tx->fresh()->status)->toBe(MpesaStatus::Ignored)
        ->and($this->ledger->balance($this->chama, AccountCode::UnidentifiedReceipts)->cents)->toBe(50_000);
});
