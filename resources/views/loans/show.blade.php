<x-layouts.app :title="'Loan · '.$loan->member->name">
    @php($mine = $loan->member_id === $me->id)
    <x-page-header :title="($mine ? 'Your loan' : 'Loan to '.$loan->member->name)" :sub="kes($loan->principal_cents).' over '.$loan->term_months.' months · '.number_format($loan->interest_bps / 100, 2).'% a month, '.strtolower($loan->method->label())">
        <x-badge :tone="match ($loan->status->value) { 'settled' => 'ok', 'defaulted', 'rejected' => 'bad', 'applied' => 'warn', default => 'primary' }">{{ $loan->status->label() }}</x-badge>
        @if ($loan->status->isOutstanding() && $daysOverdue > 0)<x-badge tone="bad">{{ $daysOverdue }} days late</x-badge>@endif
    </x-page-header>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            @if ($loan->status->isOutstanding())
                <section class="grid gap-4 sm:grid-cols-3">
                    <x-stat label="Principal left" :value="kes($loan->outstandingPrincipal())" />
                    <x-stat label="Total still owed" :value="kes($loan->outstandingTotal())" note="Principal, interest and penalties" />
                    <x-stat label="Behind by" :value="kes($arrears)" :tone="$arrears->isPositive() ? 'bad' : null" />
                </section>
            @endif

            <section class="card" aria-labelledby="sched">
                <h2 id="sched" class="px-5 pt-5 text-lg font-semibold">{{ $loan->installments->isEmpty() ? 'Projected repayment schedule' : 'Repayment schedule' }}</h2>
                @if ($loan->installments->isEmpty())
                    <p class="px-5 text-sm text-muted">Dates assume the loan is paid out today. The real schedule is fixed when the treasurer pays it out.</p>
                @endif
                <div class="table-wrap mt-2">
                    <table class="table">
                        <thead><tr><th scope="col">#</th><th scope="col">Due</th><th scope="col" class="r">Principal</th><th scope="col" class="r">Interest</th><th scope="col" class="r">Penalty</th><th scope="col" class="r">Owing</th></tr></thead>
                        <tbody>
                        @if ($loan->installments->isNotEmpty())
                            @foreach ($loan->installments as $i)
                                @php($late = ! $i->isCleared() && $i->due_on->lt($today))
                                <tr>
                                    <td class="num">{{ $i->number }}</td>
                                    <td class="num whitespace-nowrap">{{ $i->due_on->format('j M Y') }}</td>
                                    <td class="r num">{{ kes($i->principal_cents, false) }}</td>
                                    <td class="r num">{{ kes($i->interest_cents, false) }}</td>
                                    <td class="r num">{{ $i->penalty_cents ? kes($i->penalty_cents, false) : '—' }}</td>
                                    <td class="r num">@if ($i->isCleared())<x-badge tone="ok">Paid</x-badge>@else<span @class(['font-semibold', 'text-bad' => $late])>{{ kes($i->outstanding(), false) }}</span>@endif</td>
                                </tr>
                            @endforeach
                        @else
                            @foreach ($preview as $p)
                                <tr><td class="num">{{ $p->number }}</td><td class="num whitespace-nowrap">{{ $p->dueOn->format('j M Y') }}</td><td class="r num">{{ kes($p->principal, false) }}</td><td class="r num">{{ kes($p->interest, false) }}</td><td class="r num">—</td><td class="r num font-semibold">{{ kes($p->total(), false) }}</td></tr>
                            @endforeach
                        @endif
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($loan->repayments->isNotEmpty())
                <section class="card" aria-labelledby="reps">
                    <h2 id="reps" class="px-5 pt-5 text-lg font-semibold">Repayments</h2>
                    <div class="table-wrap mt-2">
                        <table class="table">
                            <thead><tr><th scope="col">Date</th><th scope="col" class="r">Paid</th><th scope="col" class="r">Penalty</th><th scope="col" class="r">Interest</th><th scope="col" class="r">Principal</th></tr></thead>
                            <tbody>@foreach ($loan->repayments as $r)
                                <tr><td class="num whitespace-nowrap">{{ $r->paid_on->format('j M Y') }}@if ($r->is_settlement) <x-badge tone="ok">Settlement</x-badge>@endif</td><td class="r num font-semibold">{{ kes($r->amount_cents, false) }}</td><td class="r num">{{ kes($r->penalty_cents, false) }}</td><td class="r num">{{ kes($r->interest_cents, false) }}</td><td class="r num">{{ kes($r->principal_cents, false) }}</td></tr>
                            @endforeach</tbody>
                        </table>
                    </div>
                </section>
            @endif
        </div>

        <div class="space-y-6">
            <section class="card card-pad" aria-labelledby="appr">
                <h2 id="appr" class="text-lg font-semibold">Approval</h2>
                <p class="mt-1 text-sm text-muted">{{ $approvalsNeeded }} officials must approve. The borrower cannot take part.</p>
                <ul class="mt-3 space-y-2">
                    @forelse ($loan->approvals as $a)
                        <li class="flex items-start gap-2 text-sm">
                            <span @class(['mt-0.5', 'text-ok' => $a->decision === 'approve', 'text-bad' => $a->decision !== 'approve'])><x-icon :name="$a->decision === 'approve' ? 'check' : 'x'" :size="18" /></span>
                            <span><strong>{{ $a->member->name }}</strong> ({{ $a->member->role->label() }}) {{ $a->decision === 'approve' ? 'approved' : 'declined' }} on {{ $a->created_at->format('j M') }}@if ($a->comment)<br><span class="text-muted">“{{ $a->comment }}”</span>@endif</span>
                        </li>
                    @empty
                        <li class="text-sm text-muted">No decisions yet.</li>
                    @endforelse
                </ul>
                @if ($loan->purpose)<p class="mt-3 border-t border-line pt-3 text-sm"><span class="eyebrow">Purpose</span><br>{{ $loan->purpose }}</p>@endif

                @can('decide', $loan)
                    <form method="post" action="{{ route('loans.decide', $loan) }}" class="mt-4 space-y-3 border-t border-line pt-4">@csrf
                        <div class="field"><label for="comment">Comment (optional)</label><input id="comment" name="comment" class="input" maxlength="200"></div>
                        <div class="flex gap-2">
                            <button class="btn btn-primary flex-1" name="decision" value="approve" type="submit"><x-icon name="check" :size="18" /> Approve</button>
                            <button class="btn btn-danger flex-1" name="decision" value="reject" type="submit">Decline</button>
                        </div>
                    </form>
                @endcan
            </section>

            @can('disburse', $loan)
                <section class="card card-pad">
                    <h2 class="text-lg font-semibold">Pay out</h2>
                    <p class="mt-1 text-sm text-muted">Approved. Paying out fixes the schedule from today and takes {{ kes($loan->principal_cents) }} from the group's cash.</p>
                    <form method="post" action="{{ route('loans.disburse', $loan) }}" class="mt-3">@csrf<button class="btn btn-primary w-full" type="submit"><x-icon name="wallet" :size="18" /> Pay out {{ kes($loan->principal_cents) }}</button></form>
                </section>
            @endcan

            @can('repay', $loan)
                <section class="card card-pad" aria-labelledby="repay">
                    <h2 id="repay" class="text-lg font-semibold">Record a repayment</h2>
                    <form method="post" action="{{ route('loans.repay', $loan) }}" class="mt-3 space-y-3">@csrf
                        <x-field name="amount" label="Amount (KES)" inputmode="decimal" required hint="Goes to penalty first, then interest, then principal." />
                        <div class="field"><label for="method">Paid by</label><select id="method" name="method" class="select"><option value="mpesa">M-Pesa</option><option value="cash">Cash</option><option value="bank">Bank</option></select></div>
                        <x-field name="reference" label="Receipt or reference" />
                        <button class="btn btn-primary w-full" type="submit">Record repayment</button>
                    </form>
                    <form method="post" action="{{ route('loans.settle', $loan) }}" class="mt-4 border-t border-line pt-4">@csrf
                        <p class="text-sm text-muted">Settle early today for <strong class="num text-ink">{{ kes($quote) }}</strong>. Interest for later months is waived.</p>
                        <button class="btn btn-quiet mt-2 w-full" type="submit">Settle loan in full</button>
                    </form>
                </section>
            @endcan
        </div>
    </div>
</x-layouts.app>
