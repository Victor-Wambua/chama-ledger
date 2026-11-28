<?php

declare(strict_types=1);

use App\Contracts\MpesaPromptService;
use App\Enums\AccountCode;
use App\Enums\MpesaStatus;
use App\Enums\PaymentRequestStatus;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Models\Contribution;
use App\Models\JournalEntry;
use App\Models\Member;
use App\Models\MpesaTransaction;
use App\Models\PaymentRequest;
use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\MpesaImportService;
use App\Mpesa\PaymentRequestService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeMpesaPromptService;

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');
    $this->fake = new FakeMpesaPromptService;
    $this->app->instance(MpesaPromptService::class, $this->fake);

    $this->setup = chamaWithOfficers(['cycle_started_on' => '2026-01-01', 'contribution_cents' => 100_000], 2);
    $this->chama = $this->setup['chama'];
    $this->member = $this->setup['members'][0];
    $this->svc = app(PaymentRequestService::class);
    $this->ledger = app(LedgerService::class);
});

afterEach(fn () => Carbon::setTestNow());

function entryCount(object $test): int
{
    return JournalEntry::query()->where('chama_id', $test->chama->id)->count();
}

function savings(object $test, ?Member $m = null): int
{
    return $test->ledger->balance($test->chama, AccountCode::MemberSavings, ($m ?? $test->member)->id)->cents;
}

it('records and sends a request without touching the ledger', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(2500), null, $this->setup['treasurer']->user);

    expect($pr->status)->toBe(PaymentRequestStatus::Pending)
        ->and($pr->reference)->toBe("CONTRIB-{$pr->id}")
        ->and($pr->gateway_payment_id)->toBe('pay_fake1')
        ->and($pr->phone_masked)->toBe('2547****'.substr($this->member->phone, -3))
        ->and($this->fake->sent)->toHaveCount(1)
        ->and($this->fake->sent[0]['amountKes'])->toBe(2500)
        ->and($this->fake->sent[0]['phone'])->toBe($this->member->phone)
        ->and($this->fake->sent[0]['reference'])->toBe($pr->reference)
        ->and(entryCount($this))->toBe(0)
        ->and(Contribution::query()->count())->toBe(0);
});

it('refuses requests that cannot be a prompt', function (Closure $call, string $message) {
    expect(fn () => $call($this))->toThrow(LedgerException::class, $message);
    expect(PaymentRequest::query()->count())->toBe(0);
})->with([
    'cents' => [fn ($t) => $t->svc->open($t->chama, $t->member, Money::parse('10.50')), 'whole shillings'],
    'zero' => [fn ($t) => $t->svc->open($t->chama, $t->member, Money::zero()), 'whole shillings'],
    'too much' => [fn ($t) => $t->svc->open($t->chama, $t->member, Money::kes(150_001)), 'at most KES 150,000'],
    'bad month' => [fn ($t) => $t->svc->open($t->chama, $t->member, Money::kes(100), '2026-13'), 'month like 2026-03'],
    'no phone' => [fn ($t) => $t->svc->open($t->chama, tap($t->member, fn ($m) => $m->update(['phone' => null])), Money::kes(100)), 'no valid M-Pesa phone'],
    'inactive' => [fn ($t) => $t->svc->open($t->chama, tap($t->member, fn ($m) => $m->update(['active' => false])), Money::kes(100)), 'active member'],
    'other chama' => [fn ($t) => $t->svc->open($t->chama, Member::factory()->create(), Money::kes(100)), 'different chama'],
]);

it('posts only when the gateway says succeeded, arrears first, through the existing ledger code', function () {
    $this->member->update(['joined_on' => '2026-01-01']);
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(2500));

    // Pending, even if the callback has arrived: only `succeeded` counts.
    expect($this->svc->refresh($pr)->kind)->toBe('pending')
        ->and(entryCount($this))->toBe(0);

    $this->fake->report('pay_fake1', 'succeeded', 'UKSI33RRGY');
    $out = $this->svc->refresh($pr);

    expect($out->kind)->toBe('posted')
        ->and($out->splits)->toBe([['2026-01', 100_000], ['2026-02', 100_000], ['2026-03', 50_000]])
        ->and(entryCount($this))->toBe(1)
        ->and(savings($this))->toBe(250_000)
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Posted)
        ->and($this->ledger->verify($this->chama))->toBe([]);

    $tx = MpesaTransaction::query()->where('receipt', 'UKSI33RRGY')->firstOrFail();
    expect($tx->status)->toBe(MpesaStatus::Matched)
        ->and($tx->match_method)->toBe('gateway')
        ->and($tx->member_id)->toBe($this->member->id)
        ->and($tx->import_id)->toBeNull()
        ->and($pr->mpesa_transaction_id)->toBe($tx->id)
        ->and(Contribution::query()->where('mpesa_transaction_id', $tx->id)->count())->toBe(3)
        ->and(Contribution::query()->first()->method)->toBe('mpesa')
        ->and(Contribution::query()->first()->reference)->toBe('UKSI33RRGY')
        ->and($tx->paid_at->toDateTimeString())->toBe('2026-03-10 12:00:20');
});

it('posts into the month the treasurer picked when there is one', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000), '2026-02');
    $this->fake->report('pay_fake1', 'succeeded', 'PERIOD0001');

    expect($this->svc->refresh($pr)->splits)->toBe([['2026-02', 100_000]]);
});

it('cannot post twice when the gateway is polled twice', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'succeeded', 'TWICE00001');

    expect($this->svc->refresh($pr)->kind)->toBe('posted')
        ->and($this->svc->refresh($pr)->kind)->toBe('duplicate')
        ->and($this->svc->refresh($pr->fresh())->kind)->toBe('duplicate')
        ->and(entryCount($this))->toBe(1)
        ->and(savings($this))->toBe(100_000)
        ->and(MpesaTransaction::query()->count())->toBe(1);

    // Two copies of the same request, both stale, both seeing success: still one posting.
    $a = PaymentRequest::query()->find($pr->id);
    $b = PaymentRequest::query()->find($pr->id);
    expect($this->svc->apply($a, $this->fake->payments['pay_fake1'])->kind)->toBe('duplicate')
        ->and($this->svc->apply($b, $this->fake->payments['pay_fake1'])->kind)->toBe('duplicate')
        ->and(entryCount($this))->toBe(1);
});

it('does not double-post when the same receipt arrives in a pasted statement afterwards', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'succeeded', 'SAME000001');
    $this->svc->refresh($pr);

    $csv = "receipt,date,amount,phone\nSAME000001,2026-03-10 12:00:20,1000,{$this->member->phone}\n";
    $import = app(MpesaImportService::class)->import($this->chama, 'statement.csv', $csv);

    expect($import->rows_new)->toBe(0)
        ->and($import->rows_duplicate)->toBe(1)
        ->and(entryCount($this))->toBe(1)
        ->and(savings($this))->toBe(100_000);
});

it('does not double-post when the statement line was imported first', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $csv = "receipt,date,amount,phone\nFIRST00001,2026-03-10 12:00:10,1000,{$this->member->phone}\n";
    app(MpesaImportService::class)->import($this->chama, 'statement.csv', $csv);
    expect(entryCount($this))->toBe(1);

    $this->fake->report('pay_fake1', 'succeeded', 'FIRST00001');
    $out = $this->svc->refresh($pr);

    expect($out->kind)->toBe('linked')
        ->and(entryCount($this))->toBe(1)
        ->and(savings($this))->toBe(100_000)
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Posted)
        ->and($pr->journal_entry_id)->not->toBeNull();
});

it('moves a statement line that was waiting unmatched onto the member the gateway confirms', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $csv = "receipt,date,amount,phone,account_ref\nWAIT000001,2026-03-10 12:00:10,1000,0799999999,\n";
    app(MpesaImportService::class)->import($this->chama, 'statement.csv', $csv);
    expect(MpesaTransaction::query()->first()->status)->toBe(MpesaStatus::Unmatched)
        ->and(savings($this))->toBe(0);

    $this->fake->report('pay_fake1', 'succeeded', 'WAIT000001');
    $out = $this->svc->refresh($pr);

    expect($out->kind)->toBe('posted')
        ->and(savings($this))->toBe(100_000)
        ->and(MpesaTransaction::query()->first()->status)->toBe(MpesaStatus::Matched)
        ->and($this->ledger->balance($this->chama, AccountCode::UnidentifiedReceipts)->cents)->toBe(0);
});

it('holds a receipt that is already in the books for someone else', function () {
    $other = $this->setup['members'][1];
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $csv = "receipt,date,amount,phone\nOTHER00001,2026-03-10 12:00:10,1000,{$other->phone}\n";
    app(MpesaImportService::class)->import($this->chama, 'statement.csv', $csv);

    $this->fake->report('pay_fake1', 'succeeded', 'OTHER00001');

    expect($this->svc->refresh($pr)->reason)->toBe('receipt_conflict')
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Review)
        ->and(savings($this, $this->member))->toBe(0)
        ->and(savings($this, $other))->toBe(100_000);
});

it('never posts needs_review, a late success or disagreeing checks', function (array $flags, string $reason) {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'needs_review', 'REVIEW0001', $flags);

    $out = $this->svc->refresh($pr);

    expect($out->kind)->toBe('review')
        ->and($out->reason)->toBe($reason)
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Review)
        ->and(entryCount($this))->toBe(0)
        ->and(MpesaTransaction::query()->count())->toBe(0);

    // A later "succeeded" cannot rescue it either: a person decides.
    $this->fake->report('pay_fake1', 'succeeded', 'REVIEW0001', []);
    expect($this->svc->refresh($pr)->kind)->toBe('held')
        ->and(entryCount($this))->toBe(0);
})->with([
    'late success' => [['late_success'], 'late_success'],
    'callback and query disagree' => [['callback_query_mismatch'], 'callback_query_mismatch'],
    'field mismatch' => [['callback_field_mismatch'], 'callback_field_mismatch'],
    'unverified' => [['unverified_success'], 'unverified_success'],
    'push outcome unknown' => [['push_outcome_unknown'], 'push_outcome_unknown'],
    'no flag' => [[], 'needs_review'],
]);

it('holds a success that does not check out', function (array $report, string $reason) {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'succeeded', ...$report);

    expect($this->svc->refresh($pr)->reason)->toBe($reason)
        ->and(entryCount($this))->toBe(0)
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Review);
})->with([
    'different amount' => [['receipt' => 'AMOUNT0001', 'amountKes' => 999], 'amount_mismatch'],
    'different reference' => [['receipt' => 'REFER00001', 'reference' => 'CONTRIB-999'], 'reference_mismatch'],
    'no receipt' => [['receipt' => null], 'no_receipt'],
    'odd receipt' => [['receipt' => 'ab'], 'no_receipt'],
    'flag on a success' => [['receipt' => 'FLAGGED001', 'flags' => ['late_success']], 'late_success'],
]);

it('leaves the ledger alone when the prompt fails, is cancelled or times out', function (string $status) {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', $status);

    expect($this->svc->refresh($pr)->kind)->toBe('failed')
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Failed)
        ->and($pr->gateway_status)->toBe($status)
        ->and(entryCount($this))->toBe(0)
        ->and(MpesaTransaction::query()->count())->toBe(0);
})->with(['failed', 'cancelled', 'timed_out']);

it('keeps watching a timed-out prompt, and a late success is held, never posted', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'timed_out');
    $this->svc->refresh($pr);

    expect(PaymentRequest::query()->watched()->pluck('id')->all())->toBe([$pr->id]);

    $this->fake->report('pay_fake1', 'needs_review', 'LATE000001', ['late_success']);
    expect($this->svc->reconcileWatched())->toHaveCount(1)
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Review)
        ->and($pr->review_reason)->toBe('late_success')
        ->and(entryCount($this))->toBe(0);

    expect(PaymentRequest::query()->watched()->count())->toBe(0);
});

it('stops watching a timed-out prompt after half an hour', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'timed_out');
    $this->svc->refresh($pr);

    Carbon::setTestNow('2026-03-10 12:31:00');

    expect(PaymentRequest::query()->watched()->count())->toBe(0);
});

it('does not move a cancelled prompt on a later report', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'cancelled');
    $this->svc->refresh($pr);
    $this->fake->report('pay_fake1', 'succeeded', 'CANCEL0001');

    expect($this->svc->refresh($pr)->kind)->toBe('held')
        ->and(entryCount($this))->toBe(0);
});

it('refuses a gateway payment that belongs to another request', function () {
    $a = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $b = $this->svc->request($this->chama, $this->setup['members'][1], Money::kes(1000));

    expect(fn () => $this->svc->apply($b, $this->fake->payments['pay_fake1']))->toThrow(LedgerException::class, 'different request');
    expect($a->refresh()->gateway_payment_id)->toBe('pay_fake1');
});

it('marks a request failed when the gateway refuses it, and keeps it when the answer was lost', function () {
    $this->fake->failNextRequest = new GatewayException(GatewayException::RATE_LIMITED, 'The gateway is rate limiting requests.', 30);
    expect(fn () => $this->svc->request($this->chama, $this->member, Money::kes(1000)))->toThrow(GatewayException::class);
    $refused = PaymentRequest::query()->firstOrFail();
    expect($refused->status)->toBe(PaymentRequestStatus::Failed)
        ->and($refused->note)->toContain('not sent');

    $this->fake->loseNextAnswer = true;
    expect(fn () => $this->svc->request($this->chama, $this->member, Money::kes(2000)))->toThrow(GatewayException::class);
    $lost = PaymentRequest::query()->orderByDesc('id')->firstOrFail();
    expect($lost->status)->toBe(PaymentRequestStatus::Pending)
        ->and($lost->gateway_payment_id)->toBeNull();

    // The next check finds the payment by its reference and carries on.
    $this->fake->report('pay_fake1', 'succeeded', 'LOST000001');
    expect($this->svc->refresh($lost)->kind)->toBe('posted')
        ->and($lost->refresh()->gateway_payment_id)->toBe('pay_fake1')
        ->and(entryCount($this))->toBe(1);
});

it('gives up on a prompt the gateway has never heard of', function () {
    $this->fake->failNextRequest = new GatewayException(GatewayException::UNREACHABLE, 'The payment gateway could not be reached.');
    expect(fn () => $this->svc->request($this->chama, $this->member, Money::kes(1000)))->toThrow(GatewayException::class);
    $pr = PaymentRequest::query()->firstOrFail();

    expect($this->svc->refresh($pr)->kind)->toBe('pending');

    Carbon::setTestNow('2026-03-10 12:11:00');
    expect($this->svc->refresh($pr)->kind)->toBe('failed')
        ->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Failed)
        ->and(entryCount($this))->toBe(0);
});

it('sets a held payment aside with a reason, and only a held one', function () {
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    expect(fn () => $this->svc->dismiss($pr, 'nope'))->toThrow(LedgerException::class, 'waiting for a person');

    $this->fake->report('pay_fake1', 'needs_review', null, ['callback_query_mismatch']);
    $this->svc->refresh($pr);
    $this->svc->dismiss($pr, 'Member paid cash instead', $this->setup['treasurer']->user);

    expect($pr->refresh()->status)->toBe(PaymentRequestStatus::Dismissed)
        ->and($pr->note)->toBe('Member paid cash instead')
        ->and(entryCount($this))->toBe(0);
});

it('reconciles from the command, and says so when prompts are not set up', function () {
    config(['services.mpesa_gateway.url' => '', 'services.mpesa_gateway.secret_key' => '']);
    $this->artisan('chama:reconcile-payments')->expectsOutputToContain('not set up')->assertSuccessful();

    config(['services.mpesa_gateway.url' => 'https://gateway.example', 'services.mpesa_gateway.secret_key' => 'sk_test_not_real']);
    $pr = $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->fake->report('pay_fake1', 'succeeded', 'CMD0000001');

    $this->artisan('chama:reconcile-payments')->expectsOutputToContain('1 posted')->assertSuccessful();
    $this->artisan('chama:reconcile-payments')->expectsOutputToContain('Checked 0 request(s)')->assertSuccessful();

    expect($pr->refresh()->status)->toBe(PaymentRequestStatus::Posted)
        ->and(entryCount($this))->toBe(1);
    expect(Artisan::all())->toHaveKey('chama:reconcile-payments');
});

it('stops a run when the gateway rate limits, and carries on later', function () {
    $this->svc->request($this->chama, $this->member, Money::kes(1000));
    $this->svc->request($this->chama, $this->setup['members'][1], Money::kes(1000));
    $this->fake->failReads = new GatewayException(GatewayException::RATE_LIMITED, 'slow down', 30);

    expect($this->svc->reconcileWatched())->toBe([])
        ->and($this->fake->reads)->toBe(1);
});
