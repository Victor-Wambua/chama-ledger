<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Expenses\ExpenseService;
use App\Ledger\LedgerException;
use App\Models\Chama;
use App\Models\Expense;
use App\Rules\KesAmount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ExpenseController extends Controller
{
    public const CATEGORIES = ['Venue and refreshments', 'Transport', 'Stationery and printing', 'Bank and M-Pesa charges', 'Welfare', 'Other'];

    public function index(Chama $chama): View
    {
        Gate::authorize('see-books');

        return view('expenses.index', [
            'expenses' => Expense::query()->where('chama_id', $chama->id)->orderByDesc('incurred_on')->orderByDesc('id')->limit(100)->get(),
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $request, Chama $chama, ExpenseService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate([
            'incurred_on' => ['required', 'date', 'before_or_equal:today'],
            'category' => ['required', 'in:'.implode(',', self::CATEGORIES)],
            'description' => ['required', 'string', 'max:160'],
            'amount' => ['required', new KesAmount],
            'reference' => ['nullable', 'string', 'max:60'],
        ]);

        try {
            $svc->record($chama, CarbonImmutable::parse($d['incurred_on']), $d['category'], $d['description'], Money::parse($d['amount']), $d['reference'] ?? null, $request->user());
        } catch (LedgerException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Expense recorded.');
    }

    public function void(Request $request, Expense $expense, ExpenseService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate(['reason' => ['required', 'string', 'max:200']]);

        try {
            $svc->void($expense, $d['reason'], $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Expense voided with a reversing entry.');
    }
}
