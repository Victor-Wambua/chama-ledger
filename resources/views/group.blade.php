<x-layouts.app title="Group books">
    <x-page-header title="Group books" sub="Everything the group holds, visible to every member. The totals below come from the same ledger the treasurer writes to.">
        <button type="button" class="btn btn-quiet" onclick="window.print()"><x-icon name="printer" :size="18" /> Print</button>
    </x-page-header>

    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @php($tb = collect($trial->rows)->keyBy('code'))
        <x-stat label="Cash and M-Pesa" :value="kes($tb['1000']['debit']->cents - $tb['1000']['credit']->cents)" icon="wallet" />
        <x-stat label="Owed to members" :value="kes($tb['2000']['credit']->cents - $tb['2000']['debit']->cents)" note="Member savings" icon="coins" />
        <x-stat label="Out on loan" :value="kes($tb['1100']['debit']->cents - $tb['1100']['credit']->cents)" :note="$loanCount.' open '.Str::plural('loan', $loanCount).($arrearsCount ? ', '.$arrearsCount.' behind' : '')" icon="loan" />
        <x-stat label="Merry-go-round pot" :value="kes($potBalance)" :note="$pot->isPositive() ? 'Pot of '.kes($pot).' per round' : 'Not in use'" icon="rotate" />
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <section class="card lg:col-span-2" aria-labelledby="cb">
            <h2 id="cb" class="px-5 pt-5 text-lg font-semibold">Cashbook</h2>
            <p class="px-5 text-sm text-muted">The 40 most recent movements of cash, newest first, with the running balance.</p>
            @if (count($cashbook) === 0)
                <x-empty icon="book" title="No cash movements yet" body="Every contribution, loan and expense will be listed here as it happens." />
            @else
                <div class="table-wrap mt-2"><table class="table">
                    <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col" class="r">In</th><th scope="col" class="r">Out</th><th scope="col" class="r">Balance</th></tr></thead>
                    <tbody>@foreach ($cashbook as $e)
                        <tr><td class="num whitespace-nowrap">{{ \Carbon\Carbon::parse($e['date'])->format('j M y') }}</td><td>{{ $e['description'] }}</td>
                            <td class="r num text-ok">{{ $e['in']->isPositive() ? kes($e['in'], false) : '' }}</td><td class="r num text-bad">{{ $e['out']->isPositive() ? kes($e['out'], false) : '' }}</td><td class="r num font-semibold">{{ kes($e['balance'], false) }}</td></tr>
                    @endforeach</tbody></table></div>
            @endif
        </section>

        <div class="space-y-6">
            <section class="card card-pad" aria-labelledby="tbh">
                <h2 id="tbh" class="text-lg font-semibold">Trial balance</h2>
                <table class="table mt-2">
                    <thead><tr><th scope="col">Account</th><th scope="col" class="r">Debit</th><th scope="col" class="r">Credit</th></tr></thead>
                    <tbody>@foreach ($trial->rows as $r)
                        <tr><td>{{ $r['name'] }}</td><td class="r num">{{ $r['debit']->isPositive() ? kes($r['debit'], false) : '' }}</td><td class="r num">{{ $r['credit']->isPositive() ? kes($r['credit'], false) : '' }}</td></tr>
                    @endforeach</tbody>
                    <tfoot><tr class="font-bold"><td class="pt-3">Total</td><td class="r num pt-3">{{ kes($trial->totalDebits(), false) }}</td><td class="r num pt-3">{{ kes($trial->totalCredits(), false) }}</td></tr></tfoot>
                </table>
                <p class="mt-3 flex items-center gap-2 text-sm {{ $trial->isBalanced() ? 'text-ok' : 'text-bad' }}"><x-icon :name="$trial->isBalanced() ? 'check' : 'alert'" :size="18" /> {{ $trial->isBalanced() ? 'Debits equal credits. The books balance.' : 'The books do not balance. Tell the officials.' }}</p>
            </section>

            <section class="card card-pad" aria-labelledby="up">
                <h2 id="up" class="text-lg font-semibold">Upcoming payouts</h2>
                @forelse ($upcoming as $s)
                    <p class="mt-3 flex items-center justify-between gap-2 text-sm"><span><strong>{{ $s->member->name }}</strong><br><span class="text-muted">{{ $s->payout_month->format('F Y') }}</span></span><span class="num font-semibold">{{ kes($pot) }}</span></p>
                @empty
                    <p class="mt-2 text-sm text-muted">No rotation has been drawn yet.</p>
                @endforelse
            </section>
        </div>
    </div>
</x-layouts.app>
