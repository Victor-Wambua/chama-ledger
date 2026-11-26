<x-layouts.app :title="'Statement · '.$subject->name">
    <x-page-header :title="$subject->id === $me->id ? 'My statement' : 'Statement for '.$subject->name" :sub="$chama->name.' · member '.$subject->member_no.' · as at '.$today->format('j F Y')">
        <button type="button" class="btn btn-primary" onclick="window.print()"><x-icon name="printer" :size="18" /> Print or save as PDF</button>
    </x-page-header>

    <div class="space-y-6">
        <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Summary">
            <x-stat label="Savings balance" :value="kes($s['savings'])" note="Yours to take at share-out" />
            <x-stat label="Loan balance" :value="kes($s['loanBalance'])" :note="$s['arrears']->isPositive() ? 'Behind by '.kes($s['arrears']) : 'Principal, interest and penalties'" :tone="$s['arrears']->isPositive() ? 'bad' : null" />
            <x-stat label="Fines owing" :value="kes($s['fineBalance'])" />
            <x-stat label="Next instalment" :value="$s['nextInstallment'] ? kes($s['nextInstallment']->outstanding()) : '—'" :note="$s['nextInstallment'] ? 'Due '.$s['nextInstallment']->due_on->format('j M Y') : 'No loan instalments due'" />
        </section>

        <section class="card" aria-labelledby="hist">
            <h2 id="hist" class="px-5 pt-5 text-lg font-semibold">Savings history</h2>
            @if (count($s['savingsHistory']) === 0)
                <x-empty icon="coins" title="No contributions yet" body="Once a contribution is recorded or matched from M-Pesa, it shows here with a running balance." />
            @else
                <div class="table-wrap mt-2"><table class="table">
                    <thead><tr><th scope="col">Date</th><th scope="col">Description</th><th scope="col" class="r">Amount</th><th scope="col" class="r">Balance</th></tr></thead>
                    <tbody>@foreach ($s['savingsHistory'] as $h)
                        <tr><td class="num whitespace-nowrap">{{ \Carbon\Carbon::parse($h['date'])->format('j M Y') }}</td><td>{{ $h['description'] }}</td>
                            <td @class(['r num', 'text-bad' => $h['amount']->isNegative()])>{{ $h['amount']->isNegative() ? '' : '+' }}{{ kes($h['amount'], false) }}</td><td class="r num font-semibold">{{ kes($h['balance'], false) }}</td></tr>
                    @endforeach</tbody></table></div>
            @endif
        </section>

        <section class="card" aria-labelledby="loans">
            <h2 id="loans" class="px-5 pt-5 text-lg font-semibold">Loans</h2>
            @forelse ($s['loans'] as $l)
                <div class="border-t border-line px-5 py-4 first:border-t-0">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="font-semibold">{{ kes($l->principal_cents) }} · {{ $l->term_months }} months <span class="font-normal text-muted">({{ $l->applied_on->format('M Y') }})</span></p>
                        <x-badge :tone="match ($l->status->value) { 'settled' => 'ok', 'defaulted', 'rejected' => 'bad', 'applied' => 'warn', default => 'primary' }">{{ $l->status->label() }}</x-badge>
                    </div>
                    @if ($l->status->isOutstanding())
                        <p class="mt-1 text-sm text-muted">Still owed <strong class="num text-ink">{{ kes($l->outstandingTotal()) }}</strong>@if ($l->nextInstallment()) · next instalment {{ kes($l->nextInstallment()->outstanding()) }} on {{ $l->nextInstallment()->due_on->format('j M Y') }}@endif</p>
                    @endif
                    @if ($l->repayments->isNotEmpty())
                        <details class="mt-2 text-sm"><summary class="cursor-pointer text-primary no-print">{{ $l->repayments->count() }} {{ Str::plural('repayment', $l->repayments->count()) }}</summary>
                            <ul class="mt-1 space-y-0.5 text-muted">@foreach ($l->repayments as $r)<li class="num">{{ $r->paid_on->format('j M Y') }} · {{ kes($r->amount_cents) }}</li>@endforeach</ul></details>
                    @endif
                </div>
            @empty
                <x-empty icon="loan" title="No loans" body="You have not borrowed from the group." />
            @endforelse
        </section>

        @if ($s['fines']->isNotEmpty())
            <section class="card" aria-labelledby="fin">
                <h2 id="fin" class="px-5 pt-5 text-lg font-semibold">Fines</h2>
                <div class="table-wrap mt-2"><table class="table"><thead><tr><th scope="col">Date</th><th scope="col">Reason</th><th scope="col" class="r">Amount</th><th scope="col">Status</th></tr></thead>
                    <tbody>@foreach ($s['fines'] as $f)<tr><td class="num whitespace-nowrap">{{ $f->imposed_on->format('j M Y') }}</td><td>{{ $f->reason }}</td><td class="r num">{{ kes($f->amount_cents, false) }}</td><td>{{ $f->status->label() }}</td></tr>@endforeach</tbody></table></div>
            </section>
        @endif

        <p class="text-sm text-muted">This statement is generated from the group's ledger and is correct as at {{ $today->format('j F Y') }}. Questions about an entry go to the treasurer; no entry can be changed, only reversed by a new one.</p>
    </div>
</x-layouts.app>
