<?php

declare(strict_types=1);

namespace App\Mpesa\Gateway;

/**
 * A payment as the gateway reports it. `status` is one of pending, succeeded, failed, cancelled,
 * timed_out and needs_review. Read the current state from `status`, nowhere else.
 */
final readonly class GatewayPayment
{
    /** @param list<string> $flags */
    public function __construct(
        public string $id,
        public string $reference,
        public int $amountKes,
        public string $status,
        public ?string $receipt = null,
        public ?string $phoneMasked = null,
        public ?int $resultCode = null,
        public ?string $resultDesc = null,
        public array $flags = [],
        public ?string $updatedAt = null,
        public ?string $expiresAt = null,
    ) {}

    /** @param array<string, mixed> $data the `data` object of a gateway response */
    public static function fromArray(array $data): self
    {
        $flags = is_array($data['flags'] ?? null) ? array_values(array_filter($data['flags'], 'is_string')) : [];

        return new self(
            id: (string) ($data['id'] ?? ''),
            reference: (string) ($data['reference'] ?? ''),
            amountKes: (int) ($data['amount'] ?? 0),
            status: (string) ($data['status'] ?? ''),
            receipt: isset($data['mpesa_receipt']) && is_string($data['mpesa_receipt']) ? $data['mpesa_receipt'] : null,
            phoneMasked: isset($data['phone_masked']) && is_string($data['phone_masked']) ? $data['phone_masked'] : null,
            resultCode: isset($data['result_code']) ? (int) $data['result_code'] : null,
            resultDesc: isset($data['result_desc']) && is_string($data['result_desc']) ? $data['result_desc'] : null,
            flags: $flags,
            updatedAt: isset($data['updated_at']) && is_string($data['updated_at']) ? $data['updated_at'] : null,
            expiresAt: isset($data['expires_at']) && is_string($data['expires_at']) ? $data['expires_at'] : null,
        );
    }
}
