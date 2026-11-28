<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Contracts\MpesaPromptService;
use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\MpesaStatus;
use App\Enums\PaymentRequestStatus;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Member;
use App\Models\MpesaTransaction;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\Gateway\GatewayPayment;
use App\Notifications\ContributionReceived;
use App\Notifications\Notifier;
use App\Support\Money;
use App\Support\Period;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Collect a member's contribution with an M-Pesa prompt, and book it only when the gateway says it
 * succeeded.
 *
 * The rules, in one place:
 *  - Asking for a prompt never touches the ledger.
 *  - Only a gateway status of `succeeded` can post, and only once: the request row is locked, the
 *    gateway payment id is unique, and the M-Pesa receipt is unique per chama (the same rule the
 *    statement import uses). Polling twice, or importing a statement that has the same receipt,
 *    cannot book it twice, in either order.
 *  - needs_review (late success, callback and status check disagreeing) is never posted. It waits for
 *    a person. So do successes whose amount, reference or receipt do not check out.
 *  - Failed, cancelled and timed-out prompts leave the ledger untouched.
 *  - The posting itself is ContributionService::record(), so arrears-first allocation is unchanged.
 */
final class PaymentRequestService
{
    private const MAX_KES = 150_000;

    /** A prompt we never got an answer for is given up on after this long if the gateway has no record of it. */
    private const UNSENT_GIVE_UP_MINUTES = 10;

    public function __construct(
        private readonly MpesaPromptService $gateway,
        private readonly ContributionService $contributions,
        private readonly MpesaImportService $imports,
        private readonly Notifier $notifier,
        private readonly LedgerService $ledger,
    ) {}

    /** Record the request. Nothing is sent and nothing is posted. */
    public function open(Chama $chama, Member $member, Money $amount, ?string $period = null, ?User $by = null): PaymentRequest
    {
        if ($member->chama_id !== $chama->id) {
            throw new LedgerException('That member belongs to a different chama.');
        }
        if (! $member->active) {
            throw new LedgerException('Choose an active member of this chama.');
        }
        if (! $amount->isPositive() || $amount->cents % 100 !== 0) {
            throw new LedgerException('An M-Pesa prompt is for whole shillings, for example 1500.');
        }
        if ($amount->cents > self::MAX_KES * 100) {
            throw new LedgerException('A prompt can be for at most KES 150,000.');
        }
        if ($period !== null && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new LedgerException('Choose a month like 2026-03, or leave it blank to clear the oldest unpaid month first.');
        }
        if (Phone::normalise($member->phone) === null) {
            throw new LedgerException("{$member->name} has no valid M-Pesa phone number on file.");
        }

        return DB::transaction(function () use ($chama, $member, $amount, $period, $by): PaymentRequest {
            $request = PaymentRequest::query()->create([
                'chama_id' => $chama->id,
                'member_id' => $member->id,
                'amount_cents' => $amount->cents,
                'period' => $period,
                'idempotency_key' => 'chama-ledger-'.Str::uuid(),
                'status' => PaymentRequestStatus::Pending,
                'requested_by' => $by?->id,
            ]);
            $request->update(['reference' => "CONTRIB-{$request->id}"]);

            return $request;
        });
    }

    /**
     * Record the request and send the prompt.
     *
     * @throws GatewayException when the gateway refused or could not be reached (the request is kept either way)
     */
    public function request(Chama $chama, Member $member, Money $amount, ?string $period = null, ?User $by = null): PaymentRequest
    {
        return $this->send($this->open($chama, $member, $amount, $period, $by));
    }

    /** @throws GatewayException */
    public function send(PaymentRequest $request): PaymentRequest
    {
        $member = Member::query()->findOrFail($request->member_id);

        try {
            $payment = $this->gateway->request(
                (string) $request->reference,
                intdiv((int) $request->amount_cents, 100),
                (string) Phone::normalise($member->phone),
                'Chama contribution',
                $request->idempotency_key,
            );
        } catch (GatewayException $e) {
            if ($e->nothingWasCreated()) {
                $request->update(['status' => PaymentRequestStatus::Failed, 'note' => 'The prompt was not sent. '.$e->getMessage()]);
            } else {
                // The gateway may have created the payment before the answer was lost. Reconciling looks it up by reference.
                $request->update(['note' => 'The gateway did not answer. The next check looks the payment up by its reference.']);
            }

            throw $e;
        }

        $this->apply($request, $payment);

        return $request->refresh();
    }

    /**
     * Ask the gateway where one request stands and apply the answer. Safe to call as often as you like.
     *
     * @throws GatewayException
     */
    public function refresh(PaymentRequest $request): ReconcileOutcome
    {
        if ($request->gateway_payment_id !== null) {
            return $this->apply($request, $this->gateway->find($request->gateway_payment_id));
        }

        // We never learned the payment id (the answer to the prompt request was lost). Look for it by reference.
        $found = $this->gateway->findByReference((string) $request->reference)[0] ?? null;
        if ($found !== null) {
            return $this->apply($request, $found);
        }
        if ($request->created_at !== null && $request->created_at->lt(now()->subMinutes(self::UNSENT_GIVE_UP_MINUTES))) {
            $request->update(['status' => PaymentRequestStatus::Failed, 'note' => 'The gateway has no record of this prompt, so it was never sent.']);

            return new ReconcileOutcome('failed');
        }

        return new ReconcileOutcome('pending');
    }

    /**
     * Check every request still waiting for a final answer. Returns the outcomes by request id.
     * A rate-limited gateway stops the run early; the next run carries on.
     *
     * @return array<int, ReconcileOutcome>
     *
     * @throws GatewayException only when the gateway is not configured
     */
    public function reconcileWatched(): array
    {
        $out = [];
        foreach (PaymentRequest::query()->watched()->orderBy('id')->get() as $request) {
            try {
                $out[$request->id] = $this->refresh($request);
            } catch (GatewayException $e) {
                if ($e->kind === GatewayException::NOT_CONFIGURED) {
                    throw $e;
                }
                if ($e->kind === GatewayException::RATE_LIMITED) {
                    break;
                }
                // Unreachable or a gateway error: leave it pending and try again on the next run.
            }
        }

        return $out;
    }

    /**
     * Apply a gateway payment to a request. This is the whole of "when may money be booked", and it is
     * what the browser demo's port is tested against (see tests/Feature/DemoParityTest.php).
     */
    public function apply(PaymentRequest $request, GatewayPayment $payment): ReconcileOutcome
    {
        $outcome = DB::transaction(function () use ($request, $payment): ReconcileOutcome {
            $locked = PaymentRequest::query()->lockForUpdate()->findOrFail($request->id);

            return $this->decide($locked, $payment);
        });

        if ($outcome->kind === 'posted') {
            $this->tell($request->refresh());
        }

        return $outcome;
    }

    /** A person sets a review item aside. The ledger stays as it is. */
    public function dismiss(PaymentRequest $request, string $reason, ?User $by = null): PaymentRequest
    {
        return DB::transaction(function () use ($request, $reason, $by): PaymentRequest {
            $locked = PaymentRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status !== PaymentRequestStatus::Review) {
                throw new LedgerException('Only a payment that is waiting for a person can be set aside.');
            }
            $locked->update(['status' => PaymentRequestStatus::Dismissed, 'note' => $reason, 'resolved_by' => $by?->id]);

            return $locked;
        });
    }

    private function decide(PaymentRequest $request, GatewayPayment $payment): ReconcileOutcome
    {
        if ($request->gateway_payment_id !== null && $request->gateway_payment_id !== $payment->id) {
            throw new LedgerException('That gateway payment belongs to a different request.');
        }
        if (PaymentRequest::query()->where('gateway_payment_id', $payment->id)->where('id', '!=', $request->id)->exists()) {
            throw new LedgerException('That gateway payment is already attached to another request.');
        }

        if ($request->status === PaymentRequestStatus::Posted) {
            return new ReconcileOutcome('duplicate');
        }
        $lateWatch = $request->status === PaymentRequestStatus::Failed && $request->gateway_status === 'timed_out';
        if ($request->status !== PaymentRequestStatus::Pending && ! ($lateWatch && $payment->status === 'needs_review')) {
            return new ReconcileOutcome('held');
        }

        $request->fill([
            'gateway_payment_id' => $payment->id,
            'gateway_status' => $payment->status,
            'gateway_flags' => $payment->flags,
            'gateway_receipt' => $payment->receipt,
            'result_desc' => $payment->resultDesc !== null ? mb_substr($payment->resultDesc, 0, 250) : null,
            'phone_masked' => $payment->phoneMasked ?? $request->phone_masked,
        ]);

        return match ($payment->status) {
            'succeeded' => $this->settle($request, $payment),
            'needs_review' => $this->hold($request, PromptReasons::fromFlags($payment->flags)),
            'failed', 'cancelled', 'timed_out' => $this->fail($request, $payment),
            default => $this->wait($request),
        };
    }

    private function wait(PaymentRequest $request): ReconcileOutcome
    {
        $request->save();

        return new ReconcileOutcome('pending');
    }

    private function fail(PaymentRequest $request, GatewayPayment $payment): ReconcileOutcome
    {
        $note = match ($payment->status) {
            'cancelled' => 'The member cancelled the prompt.',
            'timed_out' => 'No answer came before the deadline. If a late confirmation turns up it is held for a person, never posted automatically.',
            default => 'M-Pesa reported that the payment did not go through'.($payment->resultDesc ? ": {$payment->resultDesc}" : '.'),
        };
        $request->fill(['status' => PaymentRequestStatus::Failed, 'note' => mb_substr($note, 0, 250)])->save();

        return new ReconcileOutcome('failed');
    }

    private function hold(PaymentRequest $request, string $reason): ReconcileOutcome
    {
        $request->fill(['status' => PaymentRequestStatus::Review, 'review_reason' => $reason, 'note' => null])->save();

        return new ReconcileOutcome('review', $reason);
    }

    private function settle(PaymentRequest $request, GatewayPayment $payment): ReconcileOutcome
    {
        foreach (PromptReasons::REVIEW_FLAGS as $flag) {
            if (in_array($flag, $payment->flags, true)) {
                return $this->hold($request, $flag);
            }
        }
        if ($payment->reference !== $request->reference) {
            return $this->hold($request, 'reference_mismatch');
        }
        if ($payment->amountKes * 100 !== (int) $request->amount_cents) {
            return $this->hold($request, 'amount_mismatch');
        }
        $receipt = strtoupper(trim((string) $payment->receipt));
        if (! preg_match('/^[A-Z0-9]{6,20}$/', $receipt)) {
            return $this->hold($request, 'no_receipt');
        }

        $chama = Chama::query()->findOrFail($request->chama_id);
        $member = Member::query()->findOrFail($request->member_id);

        $existing = MpesaTransaction::query()->where('chama_id', $chama->id)->where('receipt', $receipt)->first();
        if ($existing === null) {
            try {
                return DB::transaction(fn (): ReconcileOutcome => $this->book($request, $payment, $chama, $member, $receipt));
            } catch (UniqueConstraintViolationException) {
                // Lost a race with a statement import of the same receipt: the transaction above rolled back whole.
                $existing = MpesaTransaction::query()->where('chama_id', $chama->id)->where('receipt', $receipt)->firstOrFail();
            }
        }

        return $this->meet($request, $existing, $member);
    }

    /** First time this receipt is seen: book it as a contribution and record it like a statement line. */
    private function book(PaymentRequest $request, GatewayPayment $payment, Chama $chama, Member $member, string $receipt): ReconcileOutcome
    {
        $paidAt = CarbonImmutable::parse((string) $payment->updatedAt)->setTimezone('Africa/Nairobi');
        $by = $request->requested_by !== null ? User::query()->find($request->requested_by) : null;

        $rows = $this->contributions->record(
            $chama, $member, $request->amount(), $paidAt, method: 'mpesa', reference: $receipt, period: $request->period, by: $by,
        );
        $entryId = (int) $rows->first()->journal_entry_id;

        $tx = MpesaTransaction::query()->create([
            'chama_id' => $chama->id,
            'import_id' => null,
            'receipt' => $receipt,
            'paid_at' => $paidAt->format('Y-m-d H:i:s'),
            'amount_cents' => $request->amount_cents,
            'phone' => $payment->phoneMasked,
            'account_ref' => $request->reference,
            'payer_name' => $member->name,
            'status' => MpesaStatus::Matched,
            'match_method' => 'gateway',
            'member_id' => $member->id,
            'receipt_entry_id' => $entryId,
        ]);
        Contribution::query()->where('journal_entry_id', $entryId)->update(['mpesa_transaction_id' => $tx->id]);

        $request->fill([
            'status' => PaymentRequestStatus::Posted, 'note' => null, 'review_reason' => null,
            'mpesa_transaction_id' => $tx->id, 'journal_entry_id' => $entryId, 'posted_at' => now(),
        ])->save();

        return new ReconcileOutcome('posted', null, $rows->map(fn (Contribution $c): array => [$c->period, (int) $c->amount_cents])->values()->all());
    }

    /** The receipt is already in the books (a statement import got there first). Never book it again. */
    private function meet(PaymentRequest $request, MpesaTransaction $tx, Member $member): ReconcileOutcome
    {
        $sameAmount = (int) $tx->amount_cents === (int) $request->amount_cents;

        if ($tx->status === MpesaStatus::Matched && $tx->member_id === $member->id && $sameAmount) {
            $request->fill([
                'status' => PaymentRequestStatus::Posted, 'note' => 'This receipt was already in the books from a statement import.', 'review_reason' => null,
                'mpesa_transaction_id' => $tx->id, 'journal_entry_id' => $tx->receipt_entry_id, 'posted_at' => now(),
            ])->save();

            return new ReconcileOutcome('linked');
        }

        if ($tx->status === MpesaStatus::Unmatched && $sameAmount) {
            // The statement line had no member the importer could be sure of. The gateway knows who was asked to pay.
            $by = $request->requested_by !== null ? User::query()->find($request->requested_by) : null;
            $this->imports->resolve($tx, $member, $by);
            $tx->refresh();
            $request->fill([
                'status' => PaymentRequestStatus::Posted, 'note' => 'This receipt was waiting in the unmatched list from a statement import. It now belongs to this member.', 'review_reason' => null,
                'mpesa_transaction_id' => $tx->id, 'journal_entry_id' => $tx->receipt_entry_id, 'posted_at' => now(),
            ])->save();

            return new ReconcileOutcome('posted', null, Contribution::query()->where('mpesa_transaction_id', $tx->id)->orderBy('id')->get()->map(fn (Contribution $c): array => [$c->period, (int) $c->amount_cents])->values()->all());
        }

        return $this->hold($request, 'receipt_conflict');
    }

    private function tell(PaymentRequest $request): void
    {
        $member = Member::query()->find($request->member_id);
        if ($member === null) {
            return;
        }
        $label = Contribution::query()->where('journal_entry_id', $request->journal_entry_id)->orderBy('id')->pluck('period')->map(fn ($p) => Period::label((string) $p))->unique()->implode(', ');
        $this->notifier->send($member, new ContributionReceived($request->amount(), $label, $this->ledger->balance(Chama::query()->findOrFail($request->chama_id), AccountCode::MemberSavings, $member->id)));
    }
}
