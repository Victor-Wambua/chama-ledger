<x-layouts.app title="Home">
    @php
        $first = Str::before($me->name, ' ');
        $values = array_column($trend, 'value');
        $min = min($values); $max = max($values); $span = max($max - $min, 1);
        $points = collect($values)->map(fn ($v, $i) => round($i * (200 / max(count($values) - 1, 1)), 1).','.round(34 - (($v - $min) / $span) * 30, 1))->implode(' ');
    @endphp

    <x-page-header :title="'Habari, '.$first" :sub="$chama->name.' · '.$today->format('l, j F Y')" />

    @if (count($attention))
        <section class="card card-pad mb-6" aria-labelledby="attn">
            <h2 id="attn" class="text-lg font-semibold">Needs your attention</h2>
            <ul class="mt-3 divide-y divide-line">
                @foreach ($attention as $a)
                    <li><a href="{{ $a['url'] }}" class="flex items-center gap-3 py-3 text-ink no-underline hover:text-primary">
                        <span class="text-warn"><x-icon :name="$a['icon']" /></span><span class="flex-1">{{ $a['text'] }}</span><span aria-hidden="true">→</span>
                    </a></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" aria-label="Group position">
        <x-stat label="Cash position" :value="kes($cash)" icon="wallet" note="Cash and M-Pesa held by the group">
            <svg viewBox="0 0 200 38" class="mt-3 h-9 w-full" role="img" aria-label="Cash balance at each month end, last 12 months"><polyline points="{{ $points }}" fill="none" stroke="var(--primary)" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/></svg>
        </x-stat>
        <x-stat label="Member savings" :value="kes($savings)" icon="coins" :note="'Owed back to '.count($grid['rows']).' members'" />
        <x-stat label="Loans outstanding" :value="kes($lent)" icon="loan" :note="$lentPct.'% of savings is out on loan'">
            <div class="progress mt-3" role="progressbar" aria-valuenow="{{ $lentPct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Share of savings lent out"><span style="width: {{ $lentPct }}%"></span></div>
        </x-stat>
        <x-stat label="Earned so far" :value="kes($earned)" icon="chart" note="Loan interest and fines" />
    </section>

    <div class="mt-6 grid gap-4 lg:grid-cols-3">
        <section class="card card-pad lg:col-span-2" aria-labelledby="mine">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="mine" class="text-lg font-semibold">Your account</h2>
                <a class="btn btn-quiet btn-sm" href="{{ route('statement.mine') }}"><x-icon name="file" :size="16" /> Full statement</a>
            </div>
            <dl class="mt-4 grid gap-4 sm:grid-cols-3">
                <div><dt class="eyebrow">Your savings</dt><dd class="figure mt-1 text-2xl font-semibold">{{ kes($mine['savings']) }}</dd></div>
                <div><dt class="eyebrow">You owe</dt><dd @class(['figure mt-1 text-2xl font-semibold', 'text-bad' => $mine['arrears']->isPositive()])>{{ kes($mine['loanBalance']->add($mine['fineBalance'])) }}</dd></div>
                <div><dt class="eyebrow">You can borrow up to</dt><dd class="figure mt-1 text-2xl font-semibold">{{ kes($mine['available']) }}</dd></div>
            </dl>
            @if ($mine['nextInstallment'])
                <p class="mt-4 rounded-xl bg-surface-2 p-3 text-sm">
                    Next loan instalment: <strong class="num">{{ kes($mine['nextInstallment']->outstanding()) }}</strong>
                    due <strong>{{ $mine['nextInstallment']->due_on->format('j M Y') }}</strong>.
                    @if ($mine['arrears']->isPositive())<x-badge tone="bad">Behind by {{ kes($mine['arrears']) }}</x-badge>@endif
                </p>
            @endif
        </section>

        <section class="card card-pad" aria-labelledby="mgr">
            <h2 id="mgr" class="text-lg font-semibold">Next merry-go-round</h2>
            @if ($nextSlot)
                <p class="mt-3 font-display text-xl font-semibold">{{ $nextSlot->member->name }}</p>
                <p class="text-muted">receives the pot in {{ $nextSlot->payout_month->format('F Y') }}</p>
                <p class="figure mt-2 text-2xl font-semibold">{{ kes($pot) }}</p>
                <a class="btn btn-quiet btn-sm mt-3" href="{{ route('rotation.index') }}">See the rotation</a>
            @else
                <x-empty class="!p-4" icon="rotate" title="No rotation yet" body="Once the chairperson draws the order, the next payout appears here." />
            @endif
        </section>
    </div>

    <section class="card card-pad mt-6" aria-labelledby="heat">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 id="heat" class="text-lg font-semibold">Who has paid, month by month</h2>
                <p class="text-sm text-muted">Contribution of {{ kes($chama->contribution()) }}, due by the {{ $chama->contribution_due_day }}th (grace {{ $chama->fine_grace_days }} days).</p>
            </div>
            <p class="text-right"><span class="figure text-3xl font-semibold">{{ $grid['rate'] }}%</span><br><span class="text-sm text-muted">paid on time, last 12 months</span></p>
        </div>
        <div class="mt-4">@include('partials.heat-grid')</div>
    </section>
</x-layouts.app>
