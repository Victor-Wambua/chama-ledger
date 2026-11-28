<?php

declare(strict_types=1);

namespace App\Mpesa\Gateway;

use App\Contracts\MpesaPromptService;

/** Bound when GATEWAY_URL or GATEWAY_SECRET_KEY is not set: every call says so and sends nothing. */
final class UnconfiguredPromptService implements MpesaPromptService
{
    public function request(string $reference, int $amountKes, string $phone, string $description, string $idempotencyKey): GatewayPayment
    {
        throw $this->error();
    }

    public function find(string $paymentId): GatewayPayment
    {
        throw $this->error();
    }

    public function findByReference(string $reference): array
    {
        throw $this->error();
    }

    private function error(): GatewayException
    {
        return new GatewayException(GatewayException::NOT_CONFIGURED, 'M-Pesa prompts are not set up: set GATEWAY_URL and GATEWAY_SECRET_KEY in .env.');
    }
}
