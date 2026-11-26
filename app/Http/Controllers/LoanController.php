<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\LoanStatus;
use App\Loans\LoanRuleViolation;
use App\Loans\LoanScheduleCalculator;
use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\Loan;
use App\Notifications\LoanDecided;
use App\Notifications\LoanPaidOut;
use App\Notifications\Notifier;
use App\Notifications\RepaymentReceived;
use App\Rules\KesAmount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LoanController extends Controller
{
    public function index(Request $request, Chama $chama, LoanService $loans): View
    {
        $me = $request->user()->member;
        $today = CarbonImmutable::today();

        $all = Loan::query()->with(['member', 'installments', 'approvals'])->where('chama_id', $chama->id)->orderByDesc('id')->get();
        $visible = $me->isOfficial() ? $all : $all->where('member_id', $me->id);

        return view('loans.index', [
            'loans' => $visible->values(),
            'loanService' => $loans,
            'today' => $today,
            'available' => $loans->availableToBorrow($chama, $me),
        ]);
    }

    public function create(Request $request, Chama $chama, LoanService $loans): View
    {
        return view('loans.create', ['available' => $loans->availableToBorrow($chama, $request->user()->member)]);
    }

    public function store(Request $request, Chama $chama, LoanService $loans): RedirectResponse
    {
        $d = $request->validate([
            'amount' => ['required', new KesAmount],
            'term_months' => ['required', 'integer', 'min:1', 'max:'.$chama->loan_max_term_months],
            'purpose' => ['nullable', 'string', 'max:160'],
        ]);

        try {
            $loan = $loans->apply($chama, $request->user()->member, Money::parse($d['amount']), (int) $d['term_months'], $d['purpose'] ?? null, CarbonImmutable::today());
        } catch (LoanRuleViolation $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('loans.show', $loan)->with('status', 'Application sent. Two officials need to approve it.');
    }

    public function show(Chama $chama, Loan $loan, LoanService $loans, LoanScheduleCalculator $calculator): View
    {
        Gate::authorize('view', $loan);
        $loan->load(['member', 'installments', 'repayments', 'approvals.member']);
        $today = CarbonImmutable::today();

        $preview = $loan->installments->isEmpty() && $loan->status !== LoanStatus::Rejected
            ? $calculator->generate($loan->principal(), $loan->method, (int) $loan->interest_bps, (int) $loan->term_months, $today)
            : [];

        return view('loans.show', [
            'loan' => $loan,
            'preview' => $preview,
            'today' => $today,
            'arrears' => $loan->status->isOutstanding() ? $loans->arrears($loan, $today) : Money::zero(),
            'daysOverdue' => $loan->status->isOutstanding() ? $loans->daysOverdue($loan, $today) : 0,
            'quote' => $loan->status->isOutstanding() ? $loans->settlementQuote($loan, $today) : null,
            'approvalsNeeded' => (int) $chama->approvals_required,
        ]);
    }

    public function decide(Request $request, Loan $loan, LoanService $loans, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('decide', $loan);
        $d = $request->validate(['decision' => ['required', 'in:approve,reject'], 'comment' => ['nullable', 'string', 'max:200']]);

        try {
            $loan = $loans->decide($loan, $request->user()->member, $d['decision'] === 'approve', $d['comment'] ?? null);
        } catch (LoanRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        if (in_array($loan->status, [LoanStatus::Approved, LoanStatus::Rejected], true)) {
            $notifier->send($loan->member, new LoanDecided($loan, $loan->status === LoanStatus::Approved));
        }

        return back()->with('status', $d['decision'] === 'approve' ? 'Your approval is recorded.' : 'You declined this application.');
    }

    public function disburse(Request $request, Loan $loan, LoanService $loans, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('disburse', $loan);

        try {
            $loan = $loans->disburse($loan, $request->user()->member, CarbonImmutable::today(), $request->user());
        } catch (LoanRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        $notifier->send($loan->member, new LoanPaidOut($loan));

        return back()->with('status', 'Loan paid out and the repayment schedule is fixed.');
    }

    public function repay(Request $request, Loan $loan, LoanService $loans, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('repay', $loan);
        $d = $request->validate([
            'amount' => ['required', new KesAmount],
            'method' => ['required', 'in:cash,mpesa,bank'],
            'reference' => ['nullable', 'string', 'max:60'],
        ]);

        try {
            $repayment = $loans->repay($loan, Money::parse($d['amount']), CarbonImmutable::today(), $d['method'], $d['reference'] ?? null, $request->user());
        } catch (LoanRuleViolation $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $loan->refresh()->load('installments');
        $notifier->send($loan->member, new RepaymentReceived($repayment, $loan->outstandingTotal()));

        return back()->with('status', 'Repayment recorded.');
    }

    public function settle(Request $request, Loan $loan, LoanService $loans, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('repay', $loan);

        try {
            $repayment = $loans->settle($loan, CarbonImmutable::today(), $request->input('method', 'mpesa') === 'cash' ? 'cash' : 'mpesa', null, $request->user());
        } catch (LoanRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        $loan->refresh()->load('installments');
        $notifier->send($loan->member, new RepaymentReceived($repayment, $loan->outstandingTotal()));

        return back()->with('status', 'Loan settled in full.');
    }
}
