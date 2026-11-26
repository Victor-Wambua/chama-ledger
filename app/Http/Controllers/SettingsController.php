<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\LoanMethod;
use App\Models\Chama;
use App\Rules\KesAmount;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Chama $chama): View
    {
        Gate::authorize('manage-rules');

        return view('settings', ['methods' => LoanMethod::cases()]);
    }

    public function update(Request $request, Chama $chama): RedirectResponse
    {
        Gate::authorize('manage-rules');

        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'contribution' => ['required', new KesAmount],
            'mgr_contribution' => ['required', new KesAmount(true)],
            'contribution_due_day' => ['required', 'integer', 'between:1,28'],
            'fine_grace_days' => ['required', 'integer', 'between:0,28'],
            'late_fine' => ['required', new KesAmount(true)],
            'loan_interest_percent' => ['required', 'numeric', 'between:0,25'],
            'loan_method' => ['required', Rule::enum(LoanMethod::class)],
            'loan_limit_multiple' => ['required', 'integer', 'between:1,10'],
            'loan_max_term_months' => ['required', 'integer', 'between:1,36'],
            'loan_penalty_percent' => ['required', 'numeric', 'between:0,50'],
            'loan_default_after_days' => ['required', 'integer', 'between:7,365'],
            'approvals_required' => ['required', 'integer', 'between:2,3'],
            'cycle_length_months' => ['required', 'integer', 'between:1,36'],
        ]);

        $chama->update([
            'name' => $d['name'],
            'contribution_cents' => Money::parse($d['contribution'])->cents,
            'mgr_contribution_cents' => Money::parse($d['mgr_contribution'])->cents,
            'contribution_due_day' => $d['contribution_due_day'],
            'fine_grace_days' => $d['fine_grace_days'],
            'late_fine_cents' => Money::parse($d['late_fine'])->cents,
            // Percent to basis points through the string, never through a float.
            'loan_interest_bps' => $this->percentToBps($d['loan_interest_percent']),
            'loan_method' => $d['loan_method'],
            'loan_limit_multiple' => $d['loan_limit_multiple'],
            'loan_max_term_months' => $d['loan_max_term_months'],
            'loan_penalty_bps' => $this->percentToBps($d['loan_penalty_percent']),
            'loan_default_after_days' => $d['loan_default_after_days'],
            'approvals_required' => $d['approvals_required'],
            'cycle_length_months' => $d['cycle_length_months'],
        ]);

        return redirect()->route('settings.edit')->with('status', 'Rules saved. Loans already applied for keep the rules they were applied under.');
    }

    private function percentToBps(string|int|float $percent): int
    {
        return Money::parse((string) $percent)->cents;   // "2.5" -> 250: two decimal places is exactly basis points
    }
}
