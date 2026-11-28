<x-layouts.app title="M-Pesa import">
    <x-page-header title="M-Pesa statement import" sub="Upload a CSV of paybill or till payments. Members are matched by phone number, then by a reference like CHAMA-012. Uploading the same payments twice does no harm.">
        <a class="btn btn-quiet" href="{{ route('mpesa.prompts.index') }}">Request by prompt</a>
        <a class="btn btn-quiet" href="{{ route('mpesa.unmatched') }}">Unmatched queue @if ($unmatchedCount + $reviewCount)<x-badge tone="warn">{{ $unmatchedCount + $reviewCount }}</x-badge>@endif</a>
    </x-page-header>

    @can('record-money')
        <section class="card card-pad mb-6" aria-labelledby="up">
            <h2 id="up" class="text-lg font-semibold">Upload a statement</h2>
            <form method="post" action="{{ route('mpesa.import') }}" enctype="multipart/form-data" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">@csrf
                <div class="field flex-1"><label for="statement">CSV file</label><input id="statement" name="statement" type="file" accept=".csv,text/csv,text/plain" class="input !py-2" required @error('statement') aria-invalid="true" @enderror>
                    @error('statement')<p class="error" role="alert">{{ $message }}</p>@enderror</div>
                <button class="btn btn-primary" type="submit"><x-icon name="phone" :size="18" /> Import</button>
            </form>
            <details class="mt-4 text-sm"><summary class="cursor-pointer font-semibold text-primary">What should the file look like?</summary>
                <p class="mt-2 text-muted">First row is a header. Required: <code>receipt</code>, <code>date</code>, <code>amount</code>. Optional: <code>phone</code>, <code>account_ref</code>, <code>payer_name</code>.</p>
                <pre class="mt-2 overflow-x-auto rounded-xl bg-surface-2 p-3 text-xs">receipt,date,amount,phone,account_ref,payer_name
SAA1B2C3D4,2026-03-02 09:15:00,1000.00,0700 000 001,,Wanjiru Test
SAA1B2C3D5,2026-03-03 18:40:12,1000,0700000002,CHAMA-002,Achieng Demo</pre>
            </details>
        </section>
    @endcan

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card" aria-labelledby="imps">
            <h2 id="imps" class="px-5 pt-5 text-lg font-semibold">Recent imports</h2>
            @if ($imports->isEmpty())
                <x-empty icon="phone" title="No statements imported" body="Upload your first M-Pesa CSV above." />
            @else
                <ul class="mt-2 divide-y divide-line">
                    @foreach ($imports as $i)
                        <li class="px-5 py-3 text-sm">
                            <p class="font-semibold">{{ $i->filename }} <span class="font-normal text-muted">· {{ $i->created_at->format('j M Y, H:i') }}</span></p>
                            <p class="text-muted">{{ $i->rows_new }} new ({{ $i->rows_matched }} matched) · {{ $i->rows_duplicate }} already imported · {{ $i->rows_invalid }} unreadable</p>
                            @if ($i->errors)<details class="mt-1"><summary class="cursor-pointer text-bad">Show problems</summary><ul class="mt-1 list-disc pl-5 text-muted">@foreach ($i->errors as $e)<li>{{ $e }}</li>@endforeach</ul></details>@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
        <section class="card" aria-labelledby="txs">
            <h2 id="txs" class="px-5 pt-5 text-lg font-semibold">Latest payments</h2>
            @if ($recent->isEmpty())
                <x-empty icon="receipt" title="Nothing yet" body="Payments appear here after an import." />
            @else
                <div class="table-wrap mt-2"><table class="table">
                    <thead><tr><th scope="col">Receipt</th><th scope="col">Member</th><th scope="col" class="r">Amount</th></tr></thead>
                    <tbody>@foreach ($recent as $t)
                        <tr><td><span class="num font-semibold">{{ $t->receipt }}</span><br><span class="text-xs text-muted">{{ $t->paid_at->format('j M, H:i') }}</span></td>
                            <td>@if ($t->member){{ $t->member->name }}<br><span class="text-xs text-muted">by {{ str_replace('_', ' ', $t->match_method) }}</span>@elseif ($t->status === App\Enums\MpesaStatus::Ignored)<x-badge>Set aside</x-badge>@else<x-badge tone="warn">Unmatched</x-badge>@endif</td>
                            <td class="r num">{{ kes($t->amount_cents, false) }}</td></tr>
                    @endforeach</tbody></table></div>
            @endif
        </section>
    </div>
</x-layouts.app>
