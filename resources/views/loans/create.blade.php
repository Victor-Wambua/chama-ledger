<x-layouts.app title="Apply for a loan">
    <x-page-header title="Apply for a loan" sub="Your application goes to the officials. It is approved when two of them agree." />

    <div class="grid gap-6 lg:grid-cols-3">
        <form method="post" action="{{ route('loans.store') }}" class="card card-pad space-y-5 lg:col-span-2">@csrf
            <x-field name="amount" label="How much do you need? (KES)" inputmode="decimal" required :hint="'You can borrow up to '.kes($available).' today.'" />
            <div class="field">
                <label for="term_months">Repay over</label>
                <select id="term_months" name="term_months" class="select">
                    @foreach (range(1, $chama->loan_max_term_months) as $m)<option value="{{ $m }}" @selected(old('term_months', 6) == $m)>{{ $m }} {{ Str::plural('month', $m) }}</option>@endforeach
                </select>
                @error('term_months')<p class="error" role="alert">{{ $message }}</p>@enderror
            </div>
            <x-field name="purpose" label="What is it for?" hint="Optional. Officials will see this." />
            <button class="btn btn-primary" type="submit">Send application</button>
        </form>

        <aside class="card card-pad text-sm" aria-labelledby="rules">
            <h2 id="rules" class="text-base font-semibold">How loans work here</h2>
            <ul class="mt-3 space-y-2 text-muted">
                <li>Interest is <strong class="text-ink">{{ number_format($chama->loan_interest_bps / 100, 2) }}% a month</strong>, charged {{ $chama->loan_method->value === 'flat' ? 'on the full amount every month (flat)' : 'on what you still owe (reducing balance)' }}.</li>
                <li>You can borrow up to <strong class="text-ink">{{ $chama->loan_limit_multiple }}× your savings</strong>, less loans you already owe.</li>
                <li>A late instalment adds a one-off {{ number_format($chama->loan_penalty_bps / 100, 2) }}% penalty. After {{ $chama->loan_default_after_days }} days late a loan is marked in default.</li>
                <li>Each payment clears penalty first, then interest, then principal.</li>
            </ul>
        </aside>
    </div>
</x-layouts.app>
