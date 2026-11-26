<x-layouts.app title="Ledger">
    <x-page-header title="Ledger" sub="Every posting the app has ever made. Entries are never edited or deleted: a mistake is fixed by a reversing entry beside the original." />

    @if (count($problems))
        <div class="alert alert-bad mb-5" role="alert"><p class="font-semibold">The ledger check found problems:</p><ul class="mt-1 list-disc pl-5">@foreach ($problems as $p)<li>{{ $p }}</li>@endforeach</ul></div>
    @else
        <div class="alert alert-ok mb-5 flex items-center gap-2" role="status"><x-icon name="shield" :size="20" /> Ledger check passed: every entry balances and the trial balance nets to zero.</div>
    @endif

    <section class="card">
        @if ($entries->isEmpty())
            <x-empty icon="book" title="The ledger is empty" body="Entries appear as soon as the first contribution, loan or expense is recorded." />
        @else
            <ul class="divide-y divide-line">
                @foreach ($entries as $e)
                    <li class="px-5 py-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-semibold">#{{ $e->id }} · {{ $e->description }}</p>
                            <p class="text-sm text-muted num">{{ $e->entry_date->format('j M Y') }}
                                @if ($e->reverses_entry_id)<x-badge tone="warn">Reverses #{{ $e->reverses_entry_id }}</x-badge>@endif
                                @if ($e->reversedBy)<x-badge tone="bad">Reversed by #{{ $e->reversedBy->id }}</x-badge>@endif</p>
                        </div>
                        <div class="table-wrap mt-2"><table class="table !text-sm">
                            <tbody>@foreach ($e->lines as $l)
                                <tr><td class="!py-1.5 {{ $l->credit_cents > 0 ? 'pl-8' : '' }}">{{ $l->account->name }}@if ($l->member) <span class="text-muted">· {{ $l->member->name }}</span>@endif</td>
                                    <td class="r num !py-1.5 w-32">{{ $l->debit_cents > 0 ? kes($l->debit_cents, false) : '' }}</td><td class="r num !py-1.5 w-32">{{ $l->credit_cents > 0 ? kes($l->credit_cents, false) : '' }}</td></tr>
                            @endforeach</tbody></table></div>
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-line p-4">{{ $entries->links() }}</div>
        @endif
    </section>
</x-layouts.app>
