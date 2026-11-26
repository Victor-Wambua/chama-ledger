<?php

declare(strict_types=1);

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Ledger\LedgerService;
use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Member;
use App\Models\MpesaTransaction;
use App\Notifications\ContributionReceived;
use App\Notifications\InstalmentReminder;
use App\Notifications\Notifier;
use App\Support\Money;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

it('builds the whole synthetic chama, and its books balance', function () {
    $this->artisan('chama:demo')->assertSuccessful();

    $chama = Chama::query()->firstOrFail();
    $ledger = app(LedgerService::class);

    expect($chama->name)->toBe("Tumaini Women's Chama")
        ->and(Member::query()->count())->toBe(24)
        ->and(Loan::query()->count())->toBeGreaterThanOrEqual(8)
        ->and(Contribution::query()->count())->toBeGreaterThan(500)
        ->and(Fine::query()->count())->toBeGreaterThan(0)
        ->and(MpesaTransaction::query()->where('status', 'unmatched')->count())->toBe(3)
        ->and($ledger->verify($chama))->toBe([])
        ->and($ledger->trialBalance($chama)->isBalanced())->toBeTrue()
        ->and($ledger->balance($chama, AccountCode::LoansReceivable)->cents)->toBe(
            Loan::query()->with('installments')->get()->filter(fn ($l) => $l->status->isOutstanding())->sum(fn ($l) => $l->outstandingPrincipal()->cents)
        )
        ->and($ledger->balance($chama, AccountCode::MemberSavings)->cents)->toBeGreaterThan(0);
});

it('refuses to overwrite an existing chama without --fresh', function () {
    Chama::factory()->create();

    $this->artisan('chama:demo')->assertFailed();
});

it('passes the ledger check from the console', function () {
    Chama::factory()->create();

    $this->artisan('ledger:verify')->assertSuccessful();
});

it('is quiet when notifications are switched off, and sends mail and sms stubs when on', function () {
    Notification::fake();
    $w = chamaWithOfficers();
    $notifier = app(Notifier::class);

    config(['chama.notify' => false]);
    $notifier->send($w['members'][0], new ContributionReceived(Money::kes(1), 'Jan', Money::kes(1)));
    Notification::assertNothingSent();

    config(['chama.notify' => true]);
    $notifier->send($w['members'][0], new ContributionReceived(Money::kes(1), 'Jan', Money::kes(1)));
    Notification::assertSentTo($w['members'][0], ContributionReceived::class);
});

it('routes messages through the mail log and the labelled SMS stub, never a real gateway', function () {
    Log::spy();
    $w = chamaWithOfficers();
    config(['chama.notify' => true, 'chama.channels' => ['mail', 'sms', 'whatsapp']]);

    app(Notifier::class)->send($w['members'][0], new ContributionReceived(Money::kes(1_500), 'Jan 2026', Money::kes(9_000)));

    Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'SMS STUB, not sent') && str_contains($m, 'KES 1,500.00'));
    Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'WhatsApp STUB, not sent'));
});

it('reminds members three days before an instalment and flags penalties from the daily command', function () {
    Notification::fake();
    $w = chamaWithOfficers();
    $chama = $w['chama'];
    app(ContributionService::class)->record($chama, $w['members'][0], Money::kes(30_000), now()->subMonth(), period: now()->subMonth()->format('Y-m'));
    $loans = app(LoanService::class);
    $loan = $loans->apply($chama, $w['members'][0], Money::kes(10_000), 3, null, now());
    $loans->decide($loan, $w['chair'], true);
    $loans->decide($loan, $w['secretary'], true);
    app(ContributionService::class)->record($chama, $w['members'][1], Money::kes(30_000), now()->subMonth(), period: now()->subMonth()->format('Y-m'));
    $loan = $loans->disburse($loan->refresh(), $w['treasurer'], now()->startOfDay());
    $due = $loan->installments->first()->due_on->toImmutable();

    config(['chama.notify' => true]);
    $this->artisan('chama:loan-checks', ['--date' => $due->subDays(3)->toDateString()])->assertSuccessful();
    Notification::assertSentTo($w['members'][0], InstalmentReminder::class);

    $this->artisan('chama:loan-checks', ['--date' => $due->addDays(2)->toDateString()])->assertSuccessful();
    expect($loan->installments()->first()->penalty_cents)->toBeGreaterThan(0);
});
