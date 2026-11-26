<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;

/** A positive shilling amount with at most two decimals, e.g. 1500 or 1,500.50. */
final class KesAmount implements ValidationRule
{
    public function __construct(private readonly bool $allowZero = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $money = Money::parse((string) $value);
        } catch (InvalidArgumentException) {
            $fail('Enter an amount in shillings, like 1500 or 1,500.50.');

            return;
        }

        if ($money->isNegative() || (! $this->allowZero && $money->isZero())) {
            $fail('The amount must be more than zero.');
        }
        if ($money->cents > 100_000_000_00) {
            $fail('That amount is larger than this system accepts.');
        }
    }
}
