<x-layouts.app title="Merry-go-round">
    <x-page-header title="Merry-go-round" :sub="$slots->isEmpty() ? 'Each month everyone puts in a fixed amount and one member takes the whole pot.' : 'Each member puts in '.kes($chama->mgrContribution()).' a month; the member whose turn it is takes the pot of '.kes($pot).'.'" />

    @if ($slots->isEmpty())
        <section class="card">
            <x-empty icon="rotate" title="No rotation drawn yet" body="The chairperson draws the order once. After the first payout it is fixed, apart from swaps the chairperson approves.">
                @can('manage-rotation')
                    <form method="post" action="{{ route('rotation.generate') }}" class="mx-auto flex max-w-md flex-col gap-3 text-left sm:flex-row sm:items-end">@csrf
                        <x-field name="first_month" label="First payout month" type="month" :value="now()->format('Y-m')" required />
                        <div class="field"><label for="draw">Order</label><select id="draw" name="draw" class="select"><option value="order">By member number</option><option value="random">Random draw</option></select></div>
                        <button class="btn btn-primary" type="submit">Draw</button>
                    </form>
                @endcan
            </x-empty>
        </section>
    @else
        <div class="grid gap-6 lg:grid-cols-3">
            <section class="card lg:col-span-2" aria-labelledby="order">
                <h2 id="order" class="px-5 pt-5 text-lg font-semibold">Payout order</h2>
                <ol class="mt-2 divide-y divide-line">
                    @foreach ($slots as $s)
                        @php($isNext = $next && $next->id === $s->id)
                        <li @class(['flex flex-wrap items-center gap-3 px-5 py-3', 'bg-accent-soft' => $isNext])>
                            <span class="grid size-8 place-items-center rounded-full bg-surface-2 text-sm font-bold num">{{ $s->position }}</span>
                            <span class="min-w-0 flex-1"><span class="font-semibold">{{ $s->member->name }}</span>@if ($s->member_id === $me->id) <x-badge tone="primary">You</x-badge>@endif<br><span class="text-sm text-muted">{{ $s->payout_month->format('F Y') }}</span></span>
                            @if ($s->status === App\Enums\SlotStatus::Paid)
                                <span class="text-right text-sm"><x-badge tone="ok">Paid {{ $s->paid_on->format('j M') }}</x-badge><br><span class="num text-muted">{{ kes($s->paid_cents) }}</span></span>
                            @elseif ($isNext)
                                <x-badge tone="warn">Next</x-badge>
                                @can('record-money')
                                    <form method="post" action="{{ route('rotation.payout', $s) }}">@csrf<button class="btn btn-primary btn-sm" type="submit" @disabled($potBalance->lessThan($pot))>Pay out {{ kes($pot) }}</button></form>
                                @endcan
                            @else
                                <x-badge>Scheduled</x-badge>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </section>

            <div class="space-y-6">
                <x-stat label="Pot now" :value="kes($potBalance)" :note="$potBalance->lessThan($pot) ? 'Needs '.kes($pot->sub($potBalance)).' more before payout' : 'Full: ready to pay out'" icon="coins" />

                @if ($mySlot && $mySlot->status === App\Enums\SlotStatus::Scheduled)
                    <section class="card card-pad" aria-labelledby="swap">
                        <h2 id="swap" class="text-lg font-semibold">Swap your turn</h2>
                        <p class="mt-1 text-sm text-muted">You are number {{ $mySlot->position }} ({{ $mySlot->payout_month->format('M Y') }}). Ask to trade with another member; the chairperson decides.</p>
                        <form method="post" action="{{ route('rotation.swap') }}" class="mt-3 space-y-3">@csrf
                            <div class="field"><label for="with_slot_id">Trade with</label>
                                <select id="with_slot_id" name="with_slot_id" class="select" required>
                                    <option value="">Choose a turn…</option>
                                    @foreach ($slots->where('status', App\Enums\SlotStatus::Scheduled)->where('member_id', '!=', $me->id) as $s)<option value="{{ $s->id }}">{{ $s->payout_month->format('M Y') }} · {{ $s->member->name }}</option>@endforeach
                                </select></div>
                            <x-field name="reason" label="Reason" hint="Optional." />
                            <button class="btn btn-quiet w-full" type="submit">Ask for a swap</button>
                        </form>
                    </section>
                @endif

                @can('manage-rotation')
                    @unless ($hasPaid)
                        <section class="card card-pad">
                            <h2 class="text-base font-semibold">Redraw</h2>
                            <p class="mt-1 text-sm text-muted">Possible until the first payout is made.</p>
                            <form method="post" action="{{ route('rotation.generate') }}" class="mt-3 space-y-3">@csrf
                                <x-field name="first_month" label="First payout month" type="month" :value="$slots->first()->payout_month->format('Y-m')" required />
                                <div class="field"><label for="draw2">Order</label><select id="draw2" name="draw" class="select"><option value="order">By member number</option><option value="random">Random draw</option></select></div>
                                <button class="btn btn-quiet w-full" type="submit">Redraw rotation</button>
                            </form>
                        </section>
                    @endunless
                @endcan
            </div>
        </div>

        @if ($swaps->isNotEmpty())
            <section class="card mt-6" aria-labelledby="swaps">
                <h2 id="swaps" class="px-5 pt-5 text-lg font-semibold">Swap requests</h2>
                <ul class="mt-2 divide-y divide-line">
                    @foreach ($swaps as $w)
                        <li class="flex flex-wrap items-center gap-3 px-5 py-3">
                            <span class="min-w-0 flex-1 text-sm"><strong>{{ $w->requester->name }}</strong> ({{ $w->slot->payout_month->format('M Y') }}) ⇄ <strong>{{ $w->withSlot->member->name }}</strong> ({{ $w->withSlot->payout_month->format('M Y') }})@if ($w->reason)<br><span class="text-muted">“{{ $w->reason }}”</span>@endif</span>
                            @if ($w->status === App\Enums\SwapStatus::Pending)
                                @can('manage-rotation')
                                    <form method="post" action="{{ route('rotation.swap.decide', $w) }}" class="flex gap-2">@csrf
                                        <button class="btn btn-primary btn-sm" name="decision" value="approve" type="submit">Approve</button>
                                        <button class="btn btn-danger btn-sm" name="decision" value="reject" type="submit">Decline</button></form>
                                @else<x-badge tone="warn">Waiting for the chairperson</x-badge>@endcan
                            @else
                                <x-badge :tone="$w->status === App\Enums\SwapStatus::Approved ? 'ok' : null">{{ ucfirst($w->status->value) }}</x-badge>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
</x-layouts.app>
