<x-layouts.app title="Unmatched payments">
    <x-page-header title="Unmatched payments" sub="Money that arrived but could not be tied to one member. It is already in the group's cash, held as “unidentified receipts” until you assign it.">
        <a class="btn btn-quiet" href="{{ route('mpesa.index') }}">Back to import</a>
    </x-page-header>

    @if ($reviews->isNotEmpty())
        <section class="mb-6" aria-labelledby="held">
            <h2 id="held" class="text-lg font-semibold">Prompts the gateway is holding ({{ $reviews->count() }})</h2>
            <p class="mt-1 text-sm text-muted">These came from an M-Pesa prompt, not a statement. They are not in the books and are never posted automatically.</p>
            <div class="mt-3 space-y-4">
                @foreach ($reviews as $r)
                    <section class="card card-pad" aria-labelledby="held{{ $r->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="max-w-prose">
                                <p id="held{{ $r->id }}" class="figure text-2xl font-semibold">{{ kes($r->amount_cents) }}</p>
                                <p class="text-sm text-muted"><span class="num font-semibold text-ink">{{ $r->reference }}</span> · {{ $r->member->name }} · {{ $r->created_at->format('j M Y, H:i') }}@if ($r->gateway_receipt) · receipt <span class="num font-semibold text-ink">{{ $r->gateway_receipt }}</span>@endif</p>
                                <p class="mt-2 text-sm text-warn">{{ App\Mpesa\PromptReasons::text((string) $r->review_reason) }}</p>
                                <p class="mt-3 text-sm font-semibold">What to do</p>
                                <ol class="mt-1 list-decimal space-y-1 pl-5 text-sm text-muted">
                                    @foreach (App\Mpesa\PromptReasons::NEXT_STEPS as $step)<li>{{ $step }}</li>@endforeach
                                </ol>
                            </div>
                            @can('record-money')
                                <form method="post" action="{{ route('mpesa.prompts.dismiss', $r) }}" class="flex w-full gap-2 sm:w-80">@csrf
                                    <label class="sr-only" for="d{{ $r->id }}">Reason</label><input id="d{{ $r->id }}" name="reason" class="input" placeholder="Set aside: say why" required maxlength="160">
                                    <button class="btn btn-quiet" type="submit">Set aside</button>
                                </form>
                            @endcan
                        </div>
                    </section>
                @endforeach
            </div>
        </section>
    @endif

    @if ($queue->isEmpty() && $reviews->isEmpty())
        <section class="card"><x-empty icon="check" title="All caught up" body="Every imported payment has been matched to a member." /></section>
    @elseif ($queue->isNotEmpty())
        <h2 class="mb-3 text-lg font-semibold">Statement payments ({{ $queue->count() }})</h2>
        <div class="space-y-4">
            @foreach ($queue as $row)
                @php($t = $row['tx'])
                <section class="card card-pad">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="figure text-2xl font-semibold">{{ kes($t->amount_cents) }}</p>
                            <p class="text-sm text-muted"><span class="num font-semibold text-ink">{{ $t->receipt }}</span> · {{ $t->paid_at->format('j M Y, H:i') }}</p>
                            <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-sm">
                                <dt class="text-muted">Phone</dt><dd class="num">{{ $t->phone ? App\Support\Phone::display($t->phone) : '—' }}</dd>
                                <dt class="text-muted">Reference</dt><dd>{{ $t->account_ref ?: '—' }}</dd>
                                <dt class="text-muted">Payer</dt><dd>{{ $t->payer_name ?: '—' }}</dd>
                            </dl>
                            @if ($t->note)<p class="mt-2 text-sm text-warn">{{ $t->note }}</p>@endif
                        </div>
                        @can('record-money')
                            <div class="w-full space-y-3 sm:w-80">
                                @if (count($row['suggestions']))
                                    <p class="text-sm"><span class="eyebrow">Name looks like</span><br>
                                    @foreach ($row['suggestions'] as $s)
                                        <form method="post" action="{{ route('mpesa.resolve', $t) }}" class="mt-1 inline">@csrf<input type="hidden" name="member_id" value="{{ $s['member']->id }}"><button class="btn btn-quiet btn-sm" type="submit">{{ $s['member']->name }} <span class="text-muted">({{ $s['score'] }}%)</span></button></form>
                                    @endforeach</p>
                                @endif
                                <form method="post" action="{{ route('mpesa.resolve', $t) }}" class="flex gap-2">@csrf
                                    <label class="sr-only" for="m{{ $t->id }}">Member</label>
                                    <select id="m{{ $t->id }}" name="member_id" class="select" required><option value="">Assign to…</option>@foreach ($members as $m)<option value="{{ $m->id }}">{{ $m->member_no }} · {{ $m->name }}</option>@endforeach</select>
                                    <button class="btn btn-primary" type="submit">Assign</button>
                                </form>
                                <form method="post" action="{{ route('mpesa.ignore', $t) }}" class="flex gap-2">@csrf
                                    <label class="sr-only" for="i{{ $t->id }}">Reason</label><input id="i{{ $t->id }}" name="reason" class="input" placeholder="Not ours? Say why" required maxlength="160">
                                    <button class="btn btn-quiet" type="submit">Set aside</button>
                                </form>
                            </div>
                        @endcan
                    </div>
                </section>
            @endforeach
        </div>
    @endif
</x-layouts.app>
