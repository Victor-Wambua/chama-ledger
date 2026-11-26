<?php

declare(strict_types=1);

use App\Support\Money;

if (! function_exists('kes')) {
    /** Format integer cents (or a Money) as "KES 1,500.00" for display. */
    function kes(Money|int|null $amount, bool $withCurrency = true): string
    {
        $money = $amount instanceof Money ? $amount : Money::cents((int) $amount);

        return $money->format($withCurrency);
    }
}
