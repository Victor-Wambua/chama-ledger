<x-layouts.app title="Rules">
    <x-page-header title="Chama rules" sub="The rules the app applies. Changing them affects future contributions and new loan applications; loans already applied for keep the rules they started under." />
    <form method="post" action="{{ route('settings.update') }}" class="max-w-3xl space-y-6">@csrf @method('PUT')
        <section class="card card-pad grid gap-5 sm:grid-cols-2">
            <h2 class="text-lg font-semibold sm:col-span-2">Group</h2>
            <x-field name="name" label="Chama name" :value="$chama->name" required span="sm:col-span-2" />
            <x-field name="cycle_length_months" label="Cycle length (months)" type="number" :value="$chama->cycle_length_months" required hint="Savings run in cycles and are shared out at the end." />
        </section>
        <section class="card card-pad grid gap-5 sm:grid-cols-2">
            <h2 class="text-lg font-semibold sm:col-span-2">Contributions and fines</h2>
            <x-field name="contribution" label="Monthly savings (KES)" :value="number_format($chama->contribution_cents / 100, 2, '.', '')" inputmode="decimal" required />
            <x-field name="mgr_contribution" label="Merry-go-round contribution (KES)" :value="number_format($chama->mgr_contribution_cents / 100, 2, '.', '')" inputmode="decimal" required hint="0 if you do not run a merry-go-round." />
            <x-field name="contribution_due_day" label="Due day of the month" type="number" :value="$chama->contribution_due_day" required hint="1 to 28." />
            <x-field name="fine_grace_days" label="Grace days" type="number" :value="$chama->fine_grace_days" required hint="Days after the due date before a fine applies." />
            <x-field name="late_fine" label="Late contribution fine (KES)" :value="number_format($chama->late_fine_cents / 100, 2, '.', '')" inputmode="decimal" required hint="0 to switch automatic fines off." />
        </section>
        <section class="card card-pad grid gap-5 sm:grid-cols-2">
            <h2 class="text-lg font-semibold sm:col-span-2">Loans</h2>
            <x-field name="loan_interest_percent" label="Interest per month (%)" :value="rtrim(rtrim(number_format($chama->loan_interest_bps / 100, 2, '.', ''), '0'), '.')" inputmode="decimal" required />
            <div class="field"><label for="loan_method">Interest method</label>
                <select id="loan_method" name="loan_method" class="select">@foreach ($methods as $m)<option value="{{ $m->value }}" @selected($chama->loan_method === $m)>{{ $m->label() }}</option>@endforeach</select>
                <p class="hint">Flat charges interest on the original amount each month. Reducing balance charges it on what is still owed.</p></div>
            <x-field name="loan_limit_multiple" label="Borrowing limit (× savings)" type="number" :value="$chama->loan_limit_multiple" required />
            <x-field name="loan_max_term_months" label="Longest repayment period (months)" type="number" :value="$chama->loan_max_term_months" required />
            <x-field name="loan_penalty_percent" label="Late instalment penalty (%)" :value="rtrim(rtrim(number_format($chama->loan_penalty_bps / 100, 2, '.', ''), '0'), '.')" inputmode="decimal" required hint="One-off, on the overdue instalment." />
            <x-field name="loan_default_after_days" label="Mark in default after (days late)" type="number" :value="$chama->loan_default_after_days" required />
            <div class="field"><label for="approvals_required">Officials who must approve a loan</label>
                <select id="approvals_required" name="approvals_required" class="select">@foreach ([2, 3] as $n)<option value="{{ $n }}" @selected($chama->approvals_required == $n)>{{ $n }}</option>@endforeach</select>
                <p class="hint">At least two, so no single person can lend the group's money.</p></div>
        </section>
        <button class="btn btn-primary" type="submit">Save rules</button>
    </form>
</x-layouts.app>
