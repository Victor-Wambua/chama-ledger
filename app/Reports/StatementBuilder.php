<?php

declare(strict_types=1);

namespace App\Reports;

use App\Enums\AccountCode;
use App\Enums\FineStatus;
use App\Ledger\LedgerService;
use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Everything a member sees about themselves, assembled from the ledger and the loan schedules. */
final class StatementBuilder
{
    public function __construct(private readonly LedgerService $ledger, private readonly LoanService $loans) {}

    /**
     * @return array{
     *   savings: Money, mgrPaid: Money, loanBalance: Money, fineBalance: Money, available: Money,
     *   nextInstallment: ?LoanInstallment, nextLoan: ?Loan, arrears: Money,
     *   savingsHistory: list<array{date: string, description: string, amount: Money, balance: Money}>,
     *   loans: Collection<int, Loan>, fines: Collection<int, Fine>
     * }
     */
    public function build(Chama $chama, Member $member, CarbonImmutable $today): array
    {
        $loans = Loan::query()->with(['installments', 'repayments'])->where('member_id', $member->id)->orderByDesc('id')->get();
        $open = $loans->filter(fn (Loan $l) => $l->status->isOutstanding());

        $next = null;
        $nextLoan = null;
        foreach ($open as $loan) {
            $candidate = $loan->nextInstallment();
            if ($candidate !== null && ($next === null || $candidate->due_on->lessThan($next->due_on))) {
                $next = $candidate;
                $nextLoan = $loan;
            }
        }

        $fines = Fine::query()->where('member_id', $member->id)->orderByDesc('imposed_on')->get();

        return [
            'savings' => $this->ledger->balance($chama, AccountCode::MemberSavings, $member->id),
            'mgrPaid' => $this->ledger->balance($chama, AccountCode::MerryGoRoundPot, $member->id),
            'loanBalance' => $open->reduce(fn (Money $c, Loan $l) => $c->add($l->outstandingTotal()), Money::zero()),
            'fineBalance' => $fines->reduce(fn (Money $c, Fine $f) => $f->status === FineStatus::Unpaid ? $c->add($f->outstanding()) : $c, Money::zero()),
            'available' => $this->loans->availableToBorrow($chama, $member),
            'nextInstallment' => $next,
            'nextLoan' => $nextLoan,
            'arrears' => $open->reduce(fn (Money $c, Loan $l) => $c->add($this->loans->arrears($l, $today)), Money::zero()),
            'savingsHistory' => $this->savingsHistory($chama, $member),
            'loans' => $loans,
            'fines' => $fines,
        ];
    }

    /** @return list<array{date: string, description: string, amount: Money, balance: Money}> newest first */
    private function savingsHistory(Chama $chama, Member $member): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('e.chama_id', $chama->id)->where('l.member_id', $member->id)
            ->where('a.code', AccountCode::MemberSavings->value)
            ->orderBy('e.entry_date')->orderBy('e.id')
            ->get(['e.entry_date', 'e.description', 'l.debit_cents', 'l.credit_cents']);

        $balance = 0;
        $out = [];
        foreach ($rows as $r) {
            $delta = (int) $r->credit_cents - (int) $r->debit_cents;
            $balance += $delta;
            $out[] = ['date' => (string) $r->entry_date, 'description' => (string) $r->description, 'amount' => Money::cents($delta), 'balance' => Money::cents($balance)];
        }

        return array_reverse($out);
    }
}
