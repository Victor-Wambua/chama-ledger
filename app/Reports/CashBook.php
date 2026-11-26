<?php

declare(strict_types=1);

namespace App\Reports;

use App\Enums\AccountCode;
use App\Models\Chama;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** The cash account as a chronological list with a running balance: what a treasurer's notebook should have been. */
final class CashBook
{
    /**
     * @return list<array{id: int, date: string, description: string, in: Money, out: Money, balance: Money}> newest first
     */
    public function entries(Chama $chama, int $limit = 60): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.chama_id', $chama->id)
            ->where('a.code', AccountCode::Cash->value)
            ->orderBy('e.entry_date')->orderBy('e.id')->orderBy('l.id')
            ->get(['e.id as entry_id', 'e.entry_date', 'e.description', 'l.debit_cents', 'l.credit_cents']);

        $balance = 0;
        $out = [];
        foreach ($rows as $r) {
            $balance += (int) $r->debit_cents - (int) $r->credit_cents;
            $out[] = [
                'id' => (int) $r->entry_id,
                'date' => (string) $r->entry_date,
                'description' => (string) $r->description,
                'in' => Money::cents((int) $r->debit_cents),
                'out' => Money::cents((int) $r->credit_cents),
                'balance' => Money::cents($balance),
            ];
        }

        return array_slice(array_reverse($out), 0, $limit);
    }
}
