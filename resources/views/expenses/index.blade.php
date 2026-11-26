<x-layouts.app title="Expenses">
    <x-page-header title="Expenses" sub="Money the group spends on itself. Every expense reduces the cash position and stays in the ledger, even when voided." />

    @can('record-money')
        <section class="card card-pad mb-6" aria-labelledby="adde">
            <h2 id="adde" class="text-lg font-semibold">Record an expense</h2>
            <form method="post" action="{{ route('expenses.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">@csrf
                <x-field name="incurred_on" label="Date" type="date" :value="now()->format('Y-m-d')" required />
                <div class="field"><label for="category">Category</label><select id="category" name="category" class="select">@foreach ($categories as $c)<option>{{ $c }}</option>@endforeach</select></div>
                <x-field name="amount" label="Amount (KES)" inputmode="decimal" required />
                <x-field name="description" label="What was it for?" required span="sm:col-span-2" />
                <x-field name="reference" label="Receipt number" hint="Optional." />
                <div class="sm:col-span-2 lg:col-span-3"><button class="btn btn-primary" type="submit">Record expense</button></div>
            </form>
        </section>
    @endcan

    <section class="card">
        @if ($expenses->isEmpty())
            <x-empty icon="receipt" title="No expenses yet" body="Venue hire, transport or M-Pesa charges you record will show up here, with the receipt number." />
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Date</th><th scope="col">Category</th><th scope="col">Description</th><th scope="col" class="r">Amount</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    @foreach ($expenses as $e)
                        <tr @class(['opacity-50 line-through' => $e->voided_at])>
                            <td class="num whitespace-nowrap">{{ $e->incurred_on->format('j M Y') }}</td>
                            <td>{{ $e->category }}</td>
                            <td>{{ $e->description }}@if ($e->reference)<br><span class="text-xs text-muted">Receipt {{ $e->reference }}</span>@endif</td>
                            <td class="r num">{{ kes($e->amount_cents) }}</td>
                            <td class="r">
                                @if ($e->voided_at)<x-badge tone="bad">Voided</x-badge>
                                @else @can('record-money')
                                    <details class="relative"><summary class="btn btn-quiet btn-sm cursor-pointer list-none">Void</summary>
                                        <form method="post" action="{{ route('expenses.void', $e) }}" class="absolute right-0 z-10 mt-1 w-64 space-y-2 rounded-xl border border-line bg-surface p-3 text-left shadow-lg">@csrf
                                            <label class="label" for="ev{{ $e->id }}">Reason</label><input id="ev{{ $e->id }}" name="reason" class="input" required maxlength="200">
                                            <button class="btn btn-danger btn-sm" type="submit">Void expense</button></form></details>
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
