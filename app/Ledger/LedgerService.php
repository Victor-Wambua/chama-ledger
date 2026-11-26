<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Enums\AccountCode;
use App\Models\Account;
use App\Models\Chama;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Member;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The only way money moves in this app. Every business action ends in post().
 */
final class LedgerService
{
    /** @var array<string, int> */
    private array $accountIds = [];

    /**
     * Write one balanced entry. Throws before touching the database if the
     * lines do not balance; the database triggers are the second line of defence.
     *
     * @param  list<Line>  $lines
     */
    public function post(
        Chama $chama,
        CarbonInterface $date,
        string $description,
        array $lines,
        ?Model $source = null,
        ?User $by = null,
    ): JournalEntry {
        return $this->write($chama, $date, $description, $lines, $source, $by, null);
    }

    /** @param list<Line> $lines */
    private function write(
        Chama $chama,
        CarbonInterface $date,
        string $description,
        array $lines,
        ?Model $source,
        ?User $by,
        ?int $reversesEntryId,
    ): JournalEntry {
        $this->assertPostable($chama, $lines);

        return DB::transaction(function () use ($chama, $date, $description, $lines, $source, $by, $reversesEntryId): JournalEntry {
            $entry = JournalEntry::query()->create([
                'chama_id' => $chama->id,
                'entry_date' => $date->toDateString(),
                'description' => $description,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'reverses_entry_id' => $reversesEntryId,
                'line_count' => count($lines),
                'created_by' => $by?->id,
            ]);

            foreach ($lines as $line) {
                JournalLine::query()->create([
                    'journal_entry_id' => $entry->id,
                    'account_id' => $this->accountId($chama, $line->account),
                    'member_id' => $line->memberId,
                    'debit_cents' => $line->debit->cents,
                    'credit_cents' => $line->credit->cents,
                    'memo' => $line->memo,
                ]);
            }

            return $entry;
        });
    }

    /**
     * Undo an entry by posting its mirror image. The original stays in the
     * books forever; an entry can be reversed once, and a reversal cannot be reversed.
     */
    public function reverse(JournalEntry $entry, string $reason, ?CarbonInterface $date = null, ?User $by = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $reason, $date, $by): JournalEntry {
            if ($entry->reverses_entry_id !== null) {
                throw new LedgerException('A reversal entry cannot itself be reversed; post a new entry instead.');
            }
            if (JournalEntry::query()->where('reverses_entry_id', $entry->id)->exists()) {
                throw new LedgerException('This entry has already been reversed.');
            }

            $chama = Chama::query()->findOrFail($entry->chama_id);
            $accounts = Account::query()->where('chama_id', $chama->id)->pluck('code', 'id');

            $lines = $entry->lines->map(fn (JournalLine $l): Line => $this->lineFrom($l, $accounts->get($l->account_id)))
                ->map(fn (Line $l): Line => $l->swapped())
                ->all();

            return $this->write(
                $chama,
                $date ?? now(),
                "Reversal of #{$entry->id}: {$reason}",
                array_values($lines),
                $entry->source_type === null ? null : $entry->source,
                $by,
                (int) $entry->id,
            );
        });
    }

    /** Balance of one account in its normal direction, optionally for one member and as at a date. */
    public function balance(Chama $chama, AccountCode $code, ?int $memberId = null, ?CarbonInterface $asOf = null): Money
    {
        $row = $this->lineQuery($chama, $asOf)
            ->where('a.code', $code->value)
            ->when($memberId !== null, fn ($q) => $q->where('l.member_id', $memberId))
            ->selectRaw('COALESCE(SUM(l.debit_cents), 0) as debits, COALESCE(SUM(l.credit_cents), 0) as credits')
            ->first();

        $net = (int) $row->debits - (int) $row->credits;

        return Money::cents($code->type()->isDebitNormal() ? $net : -$net);
    }

    /**
     * Per-member balance of a sub-ledger account (savings, loans receivable, fines receivable).
     *
     * @return array<int, Money> member id => balance
     */
    public function memberBalances(Chama $chama, AccountCode $code, ?CarbonInterface $asOf = null): array
    {
        $rows = $this->lineQuery($chama, $asOf)
            ->where('a.code', $code->value)
            ->whereNotNull('l.member_id')
            ->groupBy('l.member_id')
            ->selectRaw('l.member_id as member_id, COALESCE(SUM(l.debit_cents), 0) - COALESCE(SUM(l.credit_cents), 0) as net')
            ->get();

        $sign = $code->type()->isDebitNormal() ? 1 : -1;
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->member_id] = Money::cents($sign * (int) $row->net);
        }

        return $out;
    }

    public function trialBalance(Chama $chama, ?CarbonInterface $asOf = null): TrialBalance
    {
        $totals = $this->lineQuery($chama, $asOf)
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id as account_id, SUM(l.debit_cents) as debits, SUM(l.credit_cents) as credits')
            ->get()
            ->keyBy('account_id');

        $rows = [];
        foreach (Account::query()->where('chama_id', $chama->id)->orderBy('code')->get() as $account) {
            $t = $totals->get($account->id);
            $net = $t === null ? 0 : (int) $t->debits - (int) $t->credits;
            $rows[] = [
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'debit' => Money::cents(max($net, 0)),
                'credit' => Money::cents(max(-$net, 0)),
            ];
        }

        return new TrialBalance($rows);
    }

    /**
     * Audit the whole book. Returns a list of problems; an empty list means
     * every entry balances and carries exactly the lines it declared.
     *
     * @return list<string>
     */
    public function verify(Chama $chama): array
    {
        $problems = [];
        $entries = DB::table('journal_entries as e')
            ->leftJoin('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->where('e.chama_id', $chama->id)
            ->groupBy('e.id', 'e.line_count')
            ->selectRaw('e.id as id, e.line_count as declared, COUNT(l.id) as actual, COALESCE(SUM(l.debit_cents), 0) as debits, COALESCE(SUM(l.credit_cents), 0) as credits')
            ->get();

        foreach ($entries as $e) {
            if ((int) $e->declared !== (int) $e->actual) {
                $problems[] = "Entry #{$e->id} declares {$e->declared} lines but has {$e->actual}.";
            }
            if ((int) $e->debits !== (int) $e->credits) {
                $problems[] = "Entry #{$e->id} is unbalanced: debits {$e->debits}, credits {$e->credits}.";
            }
        }

        if (! $this->trialBalance($chama)->isBalanced()) {
            $problems[] = 'The trial balance does not net to zero.';
        }

        return $problems;
    }

    /** @param list<Line> $lines */
    private function assertPostable(Chama $chama, array $lines): void
    {
        if (count($lines) < 2) {
            throw new LedgerException('An entry needs at least two lines.');
        }

        $debits = Money::zero();
        $credits = Money::zero();
        foreach ($lines as $line) {
            $amount = $line->debit->add($line->credit);
            if ($line->debit->isNegative() || $line->credit->isNegative() || ! $amount->isPositive()
                || ($line->debit->isPositive() && $line->credit->isPositive())) {
                throw new LedgerException('Each line must be a single positive debit or credit.');
            }
            $debits = $debits->add($line->debit);
            $credits = $credits->add($line->credit);

            if ($line->memberId !== null && ! Member::query()->whereKey($line->memberId)->where('chama_id', $chama->id)->exists()) {
                throw new LedgerException('A line refers to a member of another chama.');
            }
        }

        if (! $debits->equals($credits)) {
            throw new LedgerException("Entry does not balance: debits {$debits} vs credits {$credits}.");
        }
    }

    private function accountId(Chama $chama, AccountCode $code): int
    {
        $key = $chama->id.':'.$code->value;

        return $this->accountIds[$key] ??= (int) Account::query()
            ->where('chama_id', $chama->id)
            ->where('code', $code->value)
            ->firstOrFail()
            ->id;
    }

    private function lineFrom(JournalLine $l, ?string $code): Line
    {
        $account = AccountCode::from((string) $code);

        return $l->debit_cents > 0
            ? Line::debit($account, Money::cents((int) $l->debit_cents), $l->member_id, $l->memo)
            : Line::credit($account, Money::cents((int) $l->credit_cents), $l->member_id, $l->memo);
    }

    /** @return Builder */
    private function lineQuery(Chama $chama, ?CarbonInterface $asOf)
    {
        return DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.chama_id', $chama->id)
            ->when($asOf !== null, fn ($q) => $q->where('e.entry_date', '<=', $asOf->toDateString()));
    }
}
