<x-layouts.app title="Fines">
    <x-page-header title="Fines" :sub="'Late contributions are fined '.kes($chama->lateFine()).' automatically once the '.$chama->fine_grace_days.'-day grace period after the '.$chama->contribution_due_day.'th has passed.'" />

    @can('record-money')
        <section class="card card-pad mb-6" aria-labelledby="addf">
            <h2 id="addf" class="text-lg font-semibold">Add a fine</h2>
            <form method="post" action="{{ route('fines.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">@csrf
                <div class="field"><label for="member_id">Member</label>
                    <select id="member_id" name="member_id" class="select" required><option value="">Choose…</option>@foreach ($members as $m)<option value="{{ $m->id }}">{{ $m->member_no }} · {{ $m->name }}</option>@endforeach</select></div>
                <div class="field"><label for="kind">Kind</label>
                    <select id="kind" name="kind" class="select">@foreach ($kinds as $k)<option value="{{ $k->value }}">{{ $k->label() }}</option>@endforeach</select></div>
                <x-field name="amount" label="Amount (KES)" inputmode="decimal" required />
                <x-field name="reason" label="Reason" required />
                <div class="sm:col-span-2 lg:col-span-4"><button class="btn btn-primary" type="submit">Add fine</button></div>
            </form>
        </section>
    @endcan

    <section class="card">
        @if ($fines->isEmpty())
            <x-empty icon="scale" title="No fines yet" body="Fines for late contributions appear here by themselves. You can also add one for a missed meeting." />
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Date</th><th scope="col">Member</th><th scope="col">Reason</th><th scope="col" class="r">Amount</th><th scope="col" class="r">Owing</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    @foreach ($fines as $f)
                        <tr>
                            <td class="num whitespace-nowrap">{{ $f->imposed_on->format('j M Y') }}</td>
                            <td>{{ $f->member->name }}</td>
                            <td>{{ $f->reason }}</td>
                            <td class="r num">{{ kes($f->amount_cents) }}</td>
                            <td class="r num">{{ $f->outstanding()->isPositive() ? kes($f->outstanding()) : '—' }}</td>
                            <td><x-badge :tone="match ($f->status->value) { 'paid' => 'ok', 'waived' => null, default => 'warn' }">{{ $f->status->label() }}</x-badge></td>
                            <td class="r">
                                @can('record-money') @if ($f->status === App\Enums\FineStatus::Unpaid)
                                    <div class="flex flex-wrap justify-end gap-2">
                                        <form method="post" action="{{ route('fines.pay', $f) }}" class="flex gap-2">@csrf
                                            <label class="sr-only" for="pa{{ $f->id }}">Amount paid</label>
                                            <input id="pa{{ $f->id }}" name="amount" class="input !min-h-9 !w-24" value="{{ number_format($f->outstanding()->cents / 100, 2, '.', '') }}" inputmode="decimal">
                                            <button class="btn btn-primary btn-sm" type="submit">Paid</button>
                                        </form>
                                        <details class="relative"><summary class="btn btn-quiet btn-sm cursor-pointer list-none">Waive</summary>
                                            <form method="post" action="{{ route('fines.waive', $f) }}" class="absolute right-0 z-10 mt-1 w-64 space-y-2 rounded-xl border border-line bg-surface p-3 text-left shadow-lg">@csrf
                                                <label class="label" for="wr{{ $f->id }}">Reason</label><input id="wr{{ $f->id }}" name="reason" class="input" required maxlength="160">
                                                <button class="btn btn-danger btn-sm" type="submit">Waive fine</button></form></details>
                                    </div>
                                @endif @endcan
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.app>
