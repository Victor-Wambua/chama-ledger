<?php

declare(strict_types=1);

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\LoanStatus;
use App\Ledger\LedgerService;
use App\Loans\LoanService;
use App\Models\Contribution;
use App\Models\Loan;
use App\Models\Meeting;
use App\Models\MgrSwapRequest;
use App\Models\MpesaTransaction;
use App\Models\User;
use App\Rotation\RotationService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $w = chamaWithOfficers(['cycle_started_on' => now()->subMonths(3)->startOfMonth()->toDateString(), 'mgr_contribution_cents' => 50_000], 3);
    ['chama' => $this->chama, 'chair' => $this->chair, 'treasurer' => $this->treasurer, 'secretary' => $this->secretary, 'members' => [$this->ann, $this->bob, $this->cat]] = $w;
    $this->ledger = app(LedgerService::class);
    // Ann has KES 30,000 saved and the group holds cash.
    app(ContributionService::class)->record($this->chama, $this->ann, Money::kes(30_000), now()->subMonth(), period: now()->subMonth()->format('Y-m'));
    app(ContributionService::class)->record($this->chama, $this->bob, Money::kes(30_000), now()->subMonth(), period: now()->subMonth()->format('Y-m'));
});

it('sends guests to the login page', function () {
    $this->get('/')->assertRedirect('/login');
    $this->get('/loans')->assertRedirect('/login');
});

it('signs in with the right password only', function () {
    $user = $this->ann->user;
    $user->update(['password' => 'correct horse battery']);

    $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => $user->email, 'password' => 'correct horse battery'])->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

it('renders every main page for a member without errors', function (string $url) {
    $this->actingAs($this->ann->user)->get($url)->assertOk();
})->with(['/', '/statement', '/group', '/loans', '/loans/create', '/merry-go-round', '/meetings']);

it('renders every officials-only page for the treasurer', function (string $url) {
    $this->actingAs($this->treasurer->user)->get($url)->assertOk();
})->with(['/members', '/contributions', '/fines', '/expenses', '/mpesa', '/mpesa/unmatched', '/ledger']);

it('keeps officials-only pages and actions away from ordinary members', function () {
    $ann = $this->actingAs($this->ann->user);

    $ann->get('/ledger')->assertForbidden();
    $ann->get('/contributions')->assertForbidden();
    $ann->get('/members')->assertForbidden();
    $ann->get('/settings')->assertForbidden();
    $ann->post('/contributions', ['member_id' => $this->ann->id, 'amount' => '100', 'paid_on' => now()->toDateString(), 'kind' => 'savings', 'method' => 'cash'])->assertForbidden();
    $ann->post('/expenses', [])->assertForbidden();
    $ann->post('/mpesa/import', [])->assertForbidden();
});

it('lets only the chairperson open the rules page', function () {
    $this->actingAs($this->treasurer->user)->get('/settings')->assertForbidden();
    $this->actingAs($this->chair->user)->get('/settings')->assertOk();
});

it('lets the treasurer record a contribution, and the books follow', function () {
    $before = $this->ledger->balance($this->chama, AccountCode::Cash)->cents;

    $this->actingAs($this->treasurer->user)->post('/contributions', [
        'member_id' => $this->cat->id, 'amount' => '1,500', 'paid_on' => now()->toDateString(), 'kind' => 'savings', 'method' => 'mpesa', 'reference' => 'ABC123XYZ9',
    ])->assertRedirect('/contributions');

    expect($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe($before + 150_000)
        ->and(Contribution::query()->where('member_id', $this->cat->id)->sum('amount_cents'))->toBe(150_000);
});

it('validates money input at the boundary', function (string $amount) {
    $this->actingAs($this->treasurer->user)
        ->post('/contributions', ['member_id' => $this->cat->id, 'amount' => $amount, 'paid_on' => now()->toDateString(), 'kind' => 'savings', 'method' => 'cash'])
        ->assertSessionHasErrors('amount');
})->with(['0', '-5', 'abc', '10.999', '']);

it('runs the whole loan flow over HTTP: apply, two approvals, payout, repayment', function () {
    $this->actingAs($this->ann->user)->post('/loans', ['amount' => '20000', 'term_months' => 4, 'purpose' => 'Stock'])->assertRedirect();
    $loan = Loan::query()->firstOrFail();

    $this->actingAs($this->chair->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertRedirect();
    expect($loan->fresh()->status)->toBe(LoanStatus::Applied);

    $this->actingAs($this->secretary->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertRedirect();
    expect($loan->fresh()->status)->toBe(LoanStatus::Approved);

    $this->actingAs($this->treasurer->user)->post("/loans/{$loan->id}/disburse")->assertRedirect();
    expect($loan->fresh()->status)->toBe(LoanStatus::Active)->and($loan->installments()->count())->toBe(4);

    $this->actingAs($this->treasurer->user)->post("/loans/{$loan->id}/repay", ['amount' => '7000', 'method' => 'cash'])->assertRedirect();
    expect($loan->fresh()->repayments)->toHaveCount(1);

    $this->actingAs($this->ann->user)->get("/loans/{$loan->id}")->assertOk()->assertSee('Repayment schedule');
});

it('enforces the two-person rule at the policy layer: no self-approval, no double votes, officials only', function () {
    // The treasurer borrows against their own savings.
    app(ContributionService::class)->record($this->chama, $this->treasurer, Money::kes(30_000), now()->subMonth(), period: now()->subMonth()->format('Y-m'));
    $this->actingAs($this->treasurer->user)->post('/loans', ['amount' => '10000', 'term_months' => 3])->assertRedirect();
    $loan = Loan::query()->firstOrFail();

    $this->actingAs($this->treasurer->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertForbidden();
    $this->actingAs($this->bob->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertForbidden();

    $this->actingAs($this->chair->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertRedirect();
    $this->actingAs($this->chair->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertForbidden();
    expect($loan->fresh()->status)->toBe(LoanStatus::Applied);

    $this->actingAs($this->secretary->user)->post("/loans/{$loan->id}/decide", ['decision' => 'approve'])->assertRedirect();
    expect($loan->fresh()->status)->toBe(LoanStatus::Approved);

    // Approved, but the borrower (also the treasurer) cannot pay it out to themselves, and nobody else can either.
    $this->actingAs($this->treasurer->user)->post("/loans/{$loan->id}/disburse")->assertForbidden();
    $this->actingAs($this->chair->user)->post("/loans/{$loan->id}/disburse")->assertForbidden();
    expect($loan->fresh()->status)->toBe(LoanStatus::Approved);
});

it('shows a loan and a statement only to their owner and the officials', function () {
    $loan = app(LoanService::class)->apply($this->chama, $this->ann, Money::kes(5_000), 3, null, now());

    $this->actingAs($this->bob->user)->get("/loans/{$loan->id}")->assertForbidden();
    $this->actingAs($this->bob->user)->get("/members/{$this->ann->id}/statement")->assertForbidden();
    $this->actingAs($this->ann->user)->get("/members/{$this->ann->id}/statement")->assertOk()->assertSee('Savings history');
    $this->actingAs($this->secretary->user)->get("/loans/{$loan->id}")->assertOk();
    $this->actingAs($this->secretary->user)->get("/members/{$this->ann->id}/statement")->assertOk();
});

it('cannot see another chama’s records even by guessing ids', function () {
    $other = chamaWithOfficers();
    $foreignLoan = app(LoanService::class);
    app(ContributionService::class)->record($other['chama'], $other['members'][0], Money::kes(10_000), now()->subMonth(), period: now()->subMonth()->format('Y-m'));
    $loan = $foreignLoan->apply($other['chama'], $other['members'][0], Money::kes(1_000), 2, null, now());

    $this->actingAs($this->chair->user)->get("/loans/{$loan->id}")->assertNotFound();
    $this->actingAs($this->chair->user)->get("/members/{$other['members'][0]->id}/statement")->assertNotFound();
});

it('imports an M-Pesa CSV over HTTP, resolves the queue, and ignores a re-upload', function () {
    $csv = "receipt,date,amount,phone,account_ref\nHTT0000001,".now()->toDateString().",1500,{$this->bob->phone},\nHTT0000002,".now()->toDateString().",1500,0799000999,\n";
    $file = fn () => UploadedFile::fake()->createWithContent('statement.csv', $csv);
    $treasurer = $this->actingAs($this->treasurer->user);

    $treasurer->post('/mpesa/import', ['statement' => $file()])->assertRedirect('/mpesa');
    $treasurer->post('/mpesa/import', ['statement' => $file()])->assertRedirect('/mpesa');

    expect(MpesaTransaction::query()->count())->toBe(2);
    $unmatched = MpesaTransaction::query()->where('status', 'unmatched')->firstOrFail();

    $treasurer->get('/mpesa/unmatched')->assertOk()->assertSee('HTT0000002');
    $treasurer->post("/mpesa/{$unmatched->id}/resolve", ['member_id' => $this->cat->id])->assertRedirect();

    expect($unmatched->fresh()->status->value)->toBe('matched')
        ->and($this->ledger->balance($this->chama, AccountCode::UnidentifiedReceipts)->cents)->toBe(0)
        ->and($this->ledger->verify($this->chama))->toBe([]);
});

it('rejects a malformed statement file with a clear message', function () {
    $this->actingAs($this->treasurer->user)
        ->post('/mpesa/import', ['statement' => UploadedFile::fake()->createWithContent('bad.csv', "foo,bar\n1,2\n")])
        ->assertSessionHas('error');
});

it('lets only the chairperson decide a merry-go-round swap', function () {
    $rotation = app(RotationService::class);
    $slots = $rotation->generate($this->chama, CarbonImmutable::now());
    $mine = $slots->firstWhere('member_id', $this->ann->id);
    $theirs = $slots->firstWhere('member_id', $this->bob->id);

    $this->actingAs($this->ann->user)->post('/merry-go-round/swaps', ['with_slot_id' => $theirs->id])->assertRedirect();
    $swap = MgrSwapRequest::query()->firstOrFail();

    $this->actingAs($this->treasurer->user)->post("/merry-go-round/swaps/{$swap->id}/decide", ['decision' => 'approve'])->assertForbidden();
    $this->actingAs($this->ann->user)->post("/merry-go-round/swaps/{$swap->id}/decide", ['decision' => 'approve'])->assertForbidden();
    $this->actingAs($this->chair->user)->post("/merry-go-round/swaps/{$swap->id}/decide", ['decision' => 'approve'])->assertRedirect();

    expect($mine->fresh()->member_id)->toBe($this->bob->id);
});

it('keeps demo one-click sign-in off unless explicitly enabled', function () {
    $this->post("/demo-login/{$this->ann->id}")->assertNotFound();

    config(['chama.demo_logins' => true]);
    $this->post("/demo-login/{$this->ann->id}")->assertRedirect('/');
    $this->assertAuthenticatedAs($this->ann->user);
});

it('sends security headers on every page', function () {
    $this->get('/login')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy');
});

it('refuses a signed-in user who is not linked to an active member', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertForbidden();

    $this->ann->update(['active' => false]);
    $this->actingAs($this->ann->user)->get('/')->assertForbidden();
});

it('records meeting minutes with attendance and resolutions', function () {
    $this->actingAs($this->secretary->user)->post('/meetings', [
        'title' => 'March meeting', 'held_on' => now()->toDateString(), 'minutes' => 'All agreed.',
        'attendance' => [$this->ann->id => 'present', $this->bob->id => 'apology'],
        'resolutions' => [['text' => 'Buy a lockable cash box', 'outcome' => 'passed'], ['text' => '', 'outcome' => 'passed']],
    ])->assertRedirect();

    $m = Meeting::query()->with(['attendances', 'resolutions'])->firstOrFail();
    expect($m->resolutions)->toHaveCount(1)
        ->and($m->attendances->firstWhere('member_id', $this->ann->id)->status->value)->toBe('present')
        ->and($m->attendances->firstWhere('member_id', $this->cat->id)->status->value)->toBe('absent');

    $this->actingAs($this->ann->user)->post('/meetings', ['title' => 'x', 'held_on' => now()->toDateString()])->assertForbidden();
});

it('saves chama rules, converting percent to basis points exactly', function () {
    $this->actingAs($this->chair->user)->put('/settings', [
        'name' => 'Renamed Chama', 'contribution' => '2,500', 'mgr_contribution' => '0', 'contribution_due_day' => 8, 'fine_grace_days' => 3,
        'late_fine' => '150', 'loan_interest_percent' => '2.5', 'loan_method' => 'reducing', 'loan_limit_multiple' => 4,
        'loan_max_term_months' => 18, 'loan_penalty_percent' => '7.25', 'loan_default_after_days' => 60, 'approvals_required' => 3, 'cycle_length_months' => 12,
    ])->assertRedirect('/settings');

    $c = $this->chama->fresh();
    expect([$c->contribution_cents, $c->loan_interest_bps, $c->loan_penalty_bps, $c->loan_method->value, $c->approvals_required])
        ->toBe([250_000, 250, 725, 'reducing', 3]);
});
