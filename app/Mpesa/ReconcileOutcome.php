<?php

declare(strict_types=1);

namespace App\Mpesa;

/**
 * What happened when a gateway payment was applied to a payment request.
 *
 *   posted     the gateway said succeeded and the contribution went into the ledger
 *   linked     succeeded, but the same receipt was already in the books (a statement import got there first)
 *   duplicate  the request was already posted; nothing changed
 *   pending    still waiting for the gateway's final answer
 *   failed     did not go through; the ledger is untouched
 *   review     held for a person; the ledger is untouched
 *   held       a review, set-aside or finished-failed request; nothing changed
 */
final readonly class ReconcileOutcome
{
    /** @param list<array{string, int}> $splits period and cents, for posted outcomes */
    public function __construct(public string $kind, public ?string $reason = null, public array $splits = []) {}
}
