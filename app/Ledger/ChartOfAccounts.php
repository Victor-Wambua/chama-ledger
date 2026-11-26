<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Enums\AccountCode;
use App\Models\Account;
use App\Models\Chama;

final class ChartOfAccounts
{
    /** Create the standard accounts for a chama. Safe to call twice. */
    public static function seed(Chama $chama): void
    {
        foreach (AccountCode::cases() as $code) {
            Account::query()->firstOrCreate(
                ['chama_id' => $chama->id, 'code' => $code->value],
                ['name' => $code->label(), 'type' => $code->type()],
            );
        }
    }
}
