<x-layouts.app title="Contributions">
    <x-page-header title="Contributions" :sub="'Monthly savings of '.kes($chama->contribution()).' per member'.($chama->mgrContribution()->isPositive() ? ' and '.kes($chama->mgrContribution()).' for the merry-go-round.' : '.')" />

    @can('record-money')
        <section class="card card-pad mb-6" aria-labelledby="rec">
            <h2 id="rec" class="text-lg font-semibold">Record a payment</h2>
            <form method="post" action="{{ route('contributions.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @csrf
                <div class="field">
                    <label for="member_id">Member</label>
                    <select id="member_id" name="member_id" class="select" required>
                        <option value="">Choose…</option>
                        @foreach ($members as $m)<option value="{{ $m->id }}" @selected(old('member_id') == $m->id)>{{ $m->member_no }} · {{ $m->name }}</option>@endforeach
                    </select>
                </div>
                <x-field name="amount" label="Amount (KES)" inputmode="decimal" required hint="Large payments are spread over the oldest unpaid months first." />
                <x-field name="paid_on" label="Date paid" type="date" :value="now()->format('Y-m-d')" required />
                <div class="field">
                    <label for="kind">Type</label>
                    <select id="kind" name="kind" class="select">@foreach ($kinds as $k)<option value="{{ $k->value }}">{{ $k->label() }}</option>@endforeach</select>
                </div>
                <div class="field">
                    <label for="method">Paid by</label>
                    <select id="method" name="method" class="select"><option value="mpesa">M-Pesa</option><option value="cash">Cash</option><option value="bank">Bank</option></select>
                </div>
                <x-field name="reference" label="Receipt or reference" hint="Optional, e.g. the M-Pesa code." />
                <div class="sm:col-span-2 lg:col-span-3"><button class="btn btn-primary" type="submit"><x-icon name="check" :size="18" /> Record payment</button></div>
            </form>
        </section>
    @endcan

    <section class="card card-pad mb-6" aria-labelledby="gridh">
        <h2 id="gridh" class="text-lg font-semibold">Month by month</h2>
        <div class="mt-4">@include('partials.heat-grid')</div>
    </section>

    <section class="card" aria-labelledby="recent">
        <h2 id="recent" class="px-5 pt-5 text-lg font-semibold">Recent payments</h2>
        @if ($recent->isEmpty())
            <x-empty icon="coins" title="Nothing recorded yet" body="Record the first contribution above, or import an M-Pesa statement." />
        @else
            <div class="table-wrap mt-2">
                <table class="table">
                    <thead><tr><th scope="col">Date</th><th scope="col">Member</th><th scope="col">Month</th><th scope="col">Type</th><th scope="col" class="r">Amount</th><th scope="col">How</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    @foreach ($recent as $c)
                        <tr @class(['opacity-50 line-through' => $c->voided_at])>
                            <td class="num whitespace-nowrap">{{ $c->paid_on->format('j M Y') }}</td>
                            <td>{{ $c->member->name }}</td>
                            <td>{{ App\Support\Period::label($c->period) }}</td>
                            <td>{{ $c->kind->label() }}</td>
                            <td class="r num">{{ kes($c->amount_cents) }}</td>
                            <td>{{ ucfirst($c->method) }}@if ($c->reference)<br><span class="text-xs text-muted">{{ $c->reference }}</span>@endif</td>
                            <td class="r">
                                @if ($c->voided_at)<x-badge tone="bad">Voided</x-badge>
                                @else @can('record-money')
                                    <details class="relative"><summary class="btn btn-quiet btn-sm cursor-pointer list-none">Void</summary>
                                        <form method="post" action="{{ route('contributions.void', $c) }}" class="absolute right-0 z-10 mt-1 w-64 space-y-2 rounded-xl border border-line bg-surface p-3 text-left shadow-lg">@csrf
                                            <label class="label" for="vr{{ $c->id }}">Why is it being voided?</label>
                                            <input id="vr{{ $c->id }}" name="reason" class="input" required maxlength="200">
                                            <button class="btn btn-danger btn-sm" type="submit">Void payment</button>
                                        </form>
                                    </details>
                                @endcan @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.app>
