<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\Gateway\GatewayPayment;

/**
 * Sends an M-Pesa prompt to a member's phone and reports how it went. The one real implementation
 * (HttpMpesaPromptService) talks to the payments gateway over HTTP; tests use a fake. Nothing in the
 * ledger ever changes because of a call here: only PaymentRequestService decides what to post, and
 * only when a payment is reported as succeeded.
 */
interface MpesaPromptService
{
    /**
     * Ask the gateway to prompt a phone. The same idempotency key with the same body returns the same
     * payment, so a retry after a timeout cannot send a second prompt.
     *
     * @param  int  $amountKes  whole shillings
     * @param  string  $phone  canonical +2547XXXXXXXX
     *
     * @throws GatewayException
     */
    public function request(string $reference, int $amountKes, string $phone, string $description, string $idempotencyKey): GatewayPayment;

    /** @throws GatewayException */
    public function find(string $paymentId): GatewayPayment;

    /**
     * Every payment the gateway holds for a reference, newest first.
     *
     * @return list<GatewayPayment>
     *
     * @throws GatewayException
     */
    public function findByReference(string $reference): array;
}
