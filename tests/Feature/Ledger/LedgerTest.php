<?php

declare(strict_types=1);

use App\Enums\AccountCode;
use App\Ledger\ImmutableLedgerException;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Member;
use App\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->ledger = app(LedgerService::class);
    $this->chama = Chama::factory()->create();
    $this->post = fn (int $cents, ?int $member = null) => $this->ledger->post(
        $this->chama,
        now(),
        'Test',
        [Line::debit(AccountCode::Cash, Money::cents($cents)), Line::credit(AccountCode::MemberSavings, Money::cents($cents), $member)],
    );
});

it('posts a balanced entry and moves the right balances', function () {
    ($this->post)(150_000);

    expect($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(150_000)
        ->and($this->ledger->balance($this->chama, AccountCode::MemberSavings)->cents)->toBe(150_000);
});

it('refuses an unbalanced entry before it reaches the database', function () {
    $this->ledger->post($this->chama, now(), 'Bad', [
        Line::debit(AccountCode::Cash, Money::cents(100)),
        Line::credit(AccountCode::MemberSavings, Money::cents(99)),
    ]);
})->throws(LedgerException::class, 'does not balance');

it('refuses single-line, zero and two-sided lines', function () {
    expect(fn () => $this->ledger->post($this->chama, now(), 'x', [Line::debit(AccountCode::Cash, Money::cents(5))]))
        ->toThrow(LedgerException::class)
        ->and(fn () => $this->ledger->post($this->chama, now(), 'x', [
            Line::debit(AccountCode::Cash, Money::zero()), Line::credit(AccountCode::MemberSavings, Money::zero()),
        ]))->toThrow(LedgerException::class);
});

it('cannot update or delete entries or lines through the models', function () {
    $entry = ($this->post)(1_000);
    $line = $entry->lines()->first();

    expect(fn () => $entry->update(['description' => 'edited']))->toThrow(ImmutableLedgerException::class)
        ->and(fn () => $entry->delete())->toThrow(ImmutableLedgerException::class)
        ->and(fn () => $line->update(['debit_cents' => 1]))->toThrow(ImmutableLedgerException::class)
        ->and(fn () => $line->delete())->toThrow(ImmutableLedgerException::class);
});

it('cannot be changed even with raw SQL: the database triggers refuse', function (string $sql) {
    $entry = ($this->post)(1_000);

    DB::statement(str_replace('{id}', (string) $entry->id, $sql));
})->with([
    'update entry' => "UPDATE journal_entries SET description = 'x' WHERE id = {id}",
    'delete entry' => 'DELETE FROM journal_entries WHERE id = {id}',
    'update line' => 'UPDATE journal_lines SET debit_cents = 1 WHERE journal_entry_id = {id}',
    'delete line' => 'DELETE FROM journal_lines WHERE journal_entry_id = {id}',
])->throws(QueryException::class, 'immutable');

it('enforces balance in the database, even when the PHP guard is bypassed', function () {
    $accountId = $this->chama->accounts()->where('code', '1000')->value('id');
    $other = $this->chama->accounts()->where('code', '2000')->value('id');
    $entryId = DB::table('journal_entries')->insertGetId([
        'chama_id' => $this->chama->id, 'entry_date' => '2026-01-01', 'description' => 'raw', 'line_count' => 2,
    ]);
    DB::table('journal_lines')->insert(['journal_entry_id' => $entryId, 'account_id' => $accountId, 'debit_cents' => 500]);

    expect(fn () => DB::table('journal_lines')->insert(['journal_entry_id' => $entryId, 'account_id' => $other, 'credit_cents' => 499]))
        ->toThrow(QueryException::class, 'does not balance');
});

it('rejects malformed lines and extra lines at the database level', function () {
    $accountId = $this->chama->accounts()->where('code', '1000')->value('id');
    $entryId = DB::table('journal_entries')->insertGetId([
        'chama_id' => $this->chama->id, 'entry_date' => '2026-01-01', 'description' => 'raw', 'line_count' => 2,
    ]);

    expect(fn () => DB::table('journal_lines')->insert(['journal_entry_id' => $entryId, 'account_id' => $accountId, 'debit_cents' => 5, 'credit_cents' => 5]))
        ->toThrow(QueryException::class, 'exactly one positive side')
        ->and(fn () => DB::table('journal_lines')->insert(['journal_entry_id' => $entryId, 'account_id' => $accountId]))
        ->toThrow(QueryException::class, 'exactly one positive side');
});

it('keeps one chama out of another chama’s books', function () {
    $other = Chama::factory()->create();
    $foreignAccount = $other->accounts()->where('code', '1000')->value('id');
    $entryId = DB::table('journal_entries')->insertGetId([
        'chama_id' => $this->chama->id, 'entry_date' => '2026-01-01', 'description' => 'raw', 'line_count' => 2,
    ]);

    expect(fn () => DB::table('journal_lines')->insert(['journal_entry_id' => $entryId, 'account_id' => $foreignAccount, 'debit_cents' => 5]))
        ->toThrow(QueryException::class, 'different chamas');
});

it('corrects mistakes with a reversing entry and leaves the original in place', function () {
    $entry = ($this->post)(75_000);
    $reversal = $this->ledger->reverse($entry, 'Wrong member');

    expect($reversal->reverses_entry_id)->toBe($entry->id)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(2)
        ->and(JournalLine::query()->count())->toBe(4)
        ->and($this->ledger->trialBalance($this->chama)->isBalanced())->toBeTrue();
});

it('allows an entry to be reversed only once, and never a reversal', function () {
    $entry = ($this->post)(75_000);
    $reversal = $this->ledger->reverse($entry, 'oops');

    expect(fn () => $this->ledger->reverse($entry, 'again'))->toThrow(LedgerException::class, 'already been reversed')
        ->and(fn () => $this->ledger->reverse($reversal, 'undo the undo'))->toThrow(LedgerException::class, 'cannot itself be reversed');
});

it('tracks a sub-ledger balance per member', function () {
    $a = Member::factory()->for($this->chama)->create();
    $b = Member::factory()->for($this->chama)->create();
    ($this->post)(30_000, $a->id);
    ($this->post)(50_000, $a->id);
    ($this->post)(20_000, $b->id);

    $balances = $this->ledger->memberBalances($this->chama, AccountCode::MemberSavings);

    expect($this->ledger->balance($this->chama, AccountCode::MemberSavings, $a->id)->cents)->toBe(80_000)
        ->and($balances[$a->id]->cents)->toBe(80_000)
        ->and($balances[$b->id]->cents)->toBe(20_000);
});

it('rejects a member from another chama on a line', function () {
    $foreign = Member::factory()->create();

    $this->ledger->post($this->chama, now(), 'x', [
        Line::debit(AccountCode::Cash, Money::cents(5)),
        Line::credit(AccountCode::MemberSavings, Money::cents(5), $foreign),
    ]);
})->throws(LedgerException::class, 'another chama');

it('reports balances as at a date', function () {
    $this->ledger->post($this->chama, now()->setDate(2026, 1, 5), 'Jan', [
        Line::debit(AccountCode::Cash, Money::cents(100)), Line::credit(AccountCode::MemberSavings, Money::cents(100)),
    ]);
    $this->ledger->post($this->chama, now()->setDate(2026, 3, 5), 'Mar', [
        Line::debit(AccountCode::Cash, Money::cents(900)), Line::credit(AccountCode::MemberSavings, Money::cents(900)),
    ]);

    expect($this->ledger->balance($this->chama, AccountCode::Cash, null, now()->setDate(2026, 2, 1))->cents)->toBe(100)
        ->and($this->ledger->balance($this->chama, AccountCode::Cash)->cents)->toBe(1_000);
});

it('verify() finds nothing wrong in a healthy book', function () {
    ($this->post)(100);
    ($this->post)(250);

    expect($this->ledger->verify($this->chama))->toBe([]);
});
