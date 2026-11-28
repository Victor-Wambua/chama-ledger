<x-layouts.app title="M-Pesa prompts">
    <x-page-header title="Request a contribution by M-Pesa" sub="Send a prompt to a member's phone. The contribution is posted to the books only when the payments gateway reports the payment as succeeded, and only once.">
        <a class="btn btn-quiet" href="{{ route('mpesa.index') }}">Statement import</a>
        <a class="btn btn-quiet" href="{{ route('mpesa.unmatched') }}">Unmatched queue</a>
    </x-page-header>

    @if (! $configured)
        <section class="card card-pad mb-6" aria-labelledby="off">
            <h2 id="off" class="text-lg font-semibold">Prompts are not set up</h2>
            <p class="mt-2 text-sm text-muted">Set <code>GATEWAY_URL</code> and <code>GATEWAY_SECRET_KEY</code> in <code>.env</code> to the address and secret key of a payments gateway. Until then nothing can be sent, and statement import keeps working as before.</p>
        </section>
    @endif

    @can('record-money')
        <section class="card card-pad mb-6" aria-labelledby="ask">
            <h2 id="ask" class="text-lg font-semibold">New request</h2>
            <form method="post" action="{{ route('mpesa.prompts.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">@csrf
                <div class="field">
                    <label for="member_id">Member</label>
                    <select id="member_id" name="member_id" class="select" required @disabled(! $configured)>
                        <option value="">Choose…</option>
                        @foreach ($members as $m)<option value="{{ $m->id }}" @selected(old('member_id') == $m->id)>{{ $m->member_no }} · {{ $m->name }}</option>@endforeach
                    </select>
                    <p class="hint">The prompt goes to the phone number on the member's record.</p>
                </div>
                <x-field name="amount" label="Amount (KES)" inputmode="numeric" required hint="Whole shillings only." />
                <div class="field">
                    <label for="period">For month</label>
                    <select id="period" name="period" class="select" @disabled(! $configured)>
                        <option value="">Oldest unpaid month first</option>
                        @foreach ($months as $value => $label)<option value="{{ $value }}" @selected(old('period') === $value)>{{ $label }} only</option>@endforeach
                    </select>
                </div>
                <div class="sm:col-span-2 lg:col-span-3">
                    <button class="btn btn-primary" type="submit" @disabled(! $configured)><x-icon name="phone" :size="18" /> Send prompt</button>
                </div>
            </form>
        </section>
    @endcan

    <section class="card" aria-labelledby="reqs">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5">
            <h2 id="reqs" class="text-lg font-semibold">Requests</h2>
            @can('record-money')
                @if ($configured)
                    <form method="post" action="{{ route('mpesa.prompts.check-all') }}">@csrf<button class="btn btn-quiet btn-sm" type="submit">Check all now</button></form>
                @endif
            @endcan
        </div>
        <p class="px-5 pt-1 text-sm text-muted">This page does not refresh itself. The scheduler asks the gateway about waiting requests every minute; "Check now" asks straight away.</p>
        @if ($requests->isEmpty())
            <x-empty icon="phone" title="No requests yet" body="Send the first prompt above." />
        @else
            <div class="table-wrap mt-2"><table class="table">
                <thead><tr><th scope="col">Request</th><th scope="col">Member</th><th scope="col" class="r">Amount</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                @foreach ($requests as $r)
                    <tr>
                        <td><span class="num font-semibold">{{ $r->reference }}</span><br><span class="text-xs text-muted">{{ $r->created_at->format('j M, H:i') }}@if ($r->period) · {{ App\Support\Period::label($r->period) }}@endif</span></td>
                        <td>{{ $r->member->name }}@if ($r->phone_masked)<br><span class="text-xs text-muted">{{ $r->phone_masked }}</span>@endif</td>
                        <td class="r num">{{ kes($r->amount_cents, false) }}</td>
                        <td>
                            @php($tone = match ($r->status) { App\Enums\PaymentRequestStatus::Posted => 'ok', App\Enums\PaymentRequestStatus::Review => 'warn', App\Enums\PaymentRequestStatus::Failed => 'bad', default => null })
                            <x-badge :tone="$tone">{{ $r->status->label() }}</x-badge>
                            @if ($r->gateway_receipt && $r->status === App\Enums\PaymentRequestStatus::Posted)<br><span class="text-xs text-muted">Receipt <span class="num">{{ $r->gateway_receipt }}</span></span>@endif
                            @if ($r->note)<br><span class="text-xs text-muted">{{ $r->note }}</span>@endif
                            @if ($r->status === App\Enums\PaymentRequestStatus::Pending)<br><span class="text-xs text-muted">Not paid yet. Nothing is posted until the gateway says it succeeded.</span>@endif
                        </td>
                        <td class="r">
                            @can('record-money')
                                @if ($r->status === App\Enums\PaymentRequestStatus::Pending && $configured)
                                    <form method="post" action="{{ route('mpesa.prompts.check', $r) }}">@csrf<button class="btn btn-quiet btn-sm" type="submit">Check now<span class="sr-only"> for {{ $r->reference }}</span></button></form>
                                @endif
                            @endcan
                        </td>
                    </tr>
                @endforeach
                </tbody></table></div>
        @endif
    </section>
</x-layouts.app>
