<?php

declare(strict_types=1);

namespace App\Expenses;

use App\Enums\AccountCode;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Expense;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class ExpenseService
{
    public function __construct(private readonly LedgerService $ledger) {}

    public function record(Chama $chama, CarbonInterface $on, string $category, string $description, Money $amount, ?string $reference = null, ?User $by = null): Expense
    {
        if (! $amount->isPositive()) {
            throw new LedgerException('An expense must be more than zero.');
        }

        return DB::transaction(function () use ($chama, $on, $category, $description, $amount, $reference, $by): Expense {
            if ($this->ledger->balance($chama, AccountCode::Cash)->lessThan($amount)) {
                throw new LedgerException('The group does not have that much cash.');
            }

            $entry = $this->ledger->post($chama, $on, "Expense: {$category} — {$description}", [
                Line::debit(AccountCode::Expenses, $amount, null, $category),
                Line::credit(AccountCode::Cash, $amount),
            ], by: $by);

            return Expense::query()->create([
                'chama_id' => $chama->id,
                'incurred_on' => $on->toDateString(),
                'category' => $category,
                'description' => $description,
                'amount_cents' => $amount->cents,
                'reference' => $reference,
                'journal_entry_id' => $entry->id,
                'recorded_by' => $by?->id,
            ]);
        });
    }

    public function void(Expense $expense, string $reason, ?User $by = null): void
    {
        DB::transaction(function () use ($expense, $reason, $by): void {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($expense->voided_at !== null) {
                throw new LedgerException('This expense has already been voided.');
            }

            $reversal = $this->ledger->reverse($expense->journalEntry, $reason, by: $by);
            $expense->update(['voided_at' => now(), 'void_entry_id' => $reversal->id]);
        });
    }
}
