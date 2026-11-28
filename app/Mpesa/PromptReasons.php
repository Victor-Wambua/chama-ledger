<?php

declare(strict_types=1);

namespace App\Mpesa;

/** Why a gateway payment is waiting for a person, in words a treasurer can act on. The demo port uses the same text. */
final class PromptReasons
{
    /** Gateway flags that mean "do not post this", most telling first. */
    public const REVIEW_FLAGS = ['late_success', 'callback_query_mismatch', 'callback_field_mismatch', 'unverified_success', 'push_outcome_unknown'];

    private const TEXT = [
        'late_success' => 'A success result reached the gateway after the prompt had already timed out, so the gateway is holding it instead of marking it paid.',
        'callback_query_mismatch' => "M-Pesa's callback said the payment succeeded but the gateway's own status check disagreed, so the gateway is holding it.",
        'callback_field_mismatch' => 'The success callback did not match what was asked for (amount or phone), so the gateway is holding it.',
        'unverified_success' => 'A success result could not be verified, so the gateway is holding it.',
        'push_outcome_unknown' => 'The gateway never learned whether the prompt was sent, so it is holding the payment.',
        'amount_mismatch' => 'The gateway reports a different amount from the one requested.',
        'reference_mismatch' => "The gateway's payment carries a different reference from this request.",
        'no_receipt' => 'The gateway reports success but gave no usable M-Pesa receipt number, so there is nothing to record the payment against.',
        'receipt_conflict' => 'This M-Pesa receipt is already in the books for a different member or amount, or was set aside.',
        'needs_review' => 'The gateway marked this payment for review.',
    ];

    public const NEXT_STEPS = [
        'Nothing has been added to the books for this payment.',
        'Look for the receipt on your paybill or till statement, or ask the member for their M-Pesa message.',
        'If the money is there, import the statement. The existing import books it once, by phone number or a reference like CHAMA-012.',
        'If it is not there, or you settled it another way, set this aside and say why.',
    ];

    public static function text(string $code): string
    {
        return self::TEXT[$code] ?? self::TEXT['needs_review'];
    }

    /**
     * @param  list<string>  $flags
     */
    public static function fromFlags(array $flags): string
    {
        foreach (self::REVIEW_FLAGS as $flag) {
            if (in_array($flag, $flags, true)) {
                return $flag;
            }
        }

        return 'needs_review';
    }
}
