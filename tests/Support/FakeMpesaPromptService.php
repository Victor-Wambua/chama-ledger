<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\MpesaPromptService;
use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\Gateway\GatewayPayment;

/** A gateway that lives in memory. Tests decide what it reports; nothing ever reaches the network. */
final class FakeMpesaPromptService implements MpesaPromptService
{
    /** @var array<string, GatewayPayment> */
    public array $payments = [];

    /** @var list<array{reference: string, amountKes: int, phone: string, key: string}> */
    public array $sent = [];

    /** @var array<string, string> idempotency key => payment id */
    private array $byKey = [];

    private int $counter = 0;

    /** Throw this from the next request() call. */
    public ?GatewayException $failNextRequest = null;

    /** When set, request() records and creates the payment, then loses the answer. */
    public bool $loseNextAnswer = false;

    /** Throw this from find()/findByReference(). */
    public ?GatewayException $failReads = null;

    public int $reads = 0;

    public function request(string $reference, int $amountKes, string $phone, string $description, string $idempotencyKey): GatewayPayment
    {
        if ($this->failNextRequest !== null) {
            $e = $this->failNextRequest;
            $this->failNextRequest = null;
            throw $e;
        }
        if (isset($this->byKey[$idempotencyKey])) {
            return $this->payments[$this->byKey[$idempotencyKey]];
        }

        $this->sent[] = ['reference' => $reference, 'amountKes' => $amountKes, 'phone' => $phone, 'key' => $idempotencyKey];
        $payment = new GatewayPayment(
            id: 'pay_fake'.(++$this->counter), reference: $reference, amountKes: $amountKes, status: 'pending',
            phoneMasked: '2547****'.substr($phone, -3), updatedAt: '2026-03-10T09:00:00.000Z',
        );
        $this->payments[$payment->id] = $payment;
        $this->byKey[$idempotencyKey] = $payment->id;

        if ($this->loseNextAnswer) {
            $this->loseNextAnswer = false;
            throw new GatewayException(GatewayException::UNREACHABLE, 'The payment gateway could not be reached.');
        }

        return $payment;
    }

    public function find(string $paymentId): GatewayPayment
    {
        $this->reads++;
        if ($this->failReads !== null) {
            throw $this->failReads;
        }

        return $this->payments[$paymentId] ?? throw new GatewayException(GatewayException::NOT_FOUND, 'The gateway has no such payment.');
    }

    public function findByReference(string $reference): array
    {
        $this->reads++;
        if ($this->failReads !== null) {
            throw $this->failReads;
        }

        return array_values(array_filter(array_reverse($this->payments), fn (GatewayPayment $p) => $p->reference === $reference));
    }

    /**
     * Change what the gateway reports for a payment.
     *
     * @param  list<string>|null  $flags
     */
    public function report(string $paymentId, string $status, ?string $receipt = null, ?array $flags = null, ?int $amountKes = null, ?string $reference = null, ?string $updatedAt = null): GatewayPayment
    {
        $p = $this->payments[$paymentId];

        return $this->payments[$paymentId] = new GatewayPayment(
            id: $p->id, reference: $reference ?? $p->reference, amountKes: $amountKes ?? $p->amountKes, status: $status,
            receipt: $receipt ?? $p->receipt, phoneMasked: $p->phoneMasked, resultCode: $status === 'succeeded' ? 0 : $p->resultCode,
            resultDesc: $status === 'succeeded' ? 'The service request is processed successfully.' : $p->resultDesc,
            flags: $flags ?? $p->flags, updatedAt: $updatedAt ?? '2026-03-10T09:00:20.000Z',
        );
    }
}
