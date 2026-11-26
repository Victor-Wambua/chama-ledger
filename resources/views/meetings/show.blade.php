<x-layouts.app :title="$meeting->title">
    <x-page-header :title="$meeting->title" :sub="$meeting->held_on->format('l, j F Y').($meeting->venue ? ' · '.$meeting->venue : '')">
        <a class="btn btn-quiet" href="{{ route('meetings.index') }}">All meetings</a>
    </x-page-header>
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <section class="card card-pad"><h2 class="text-lg font-semibold">Minutes</h2>
                @if ($meeting->minutes)<div class="mt-3 whitespace-pre-line leading-relaxed">{{ $meeting->minutes }}</div>@else<p class="mt-2 text-muted">No minutes were written for this meeting.</p>@endif
            </section>
            <section class="card card-pad"><h2 class="text-lg font-semibold">Resolutions</h2>
                @forelse ($meeting->resolutions as $r)
                    <p class="mt-3 flex gap-3"><span class="figure text-muted">{{ $r->number }}.</span><span class="flex-1">{{ $r->text }}</span><x-badge :tone="$r->outcome->value === 'passed' ? 'ok' : ($r->outcome->value === 'failed' ? 'bad' : 'warn')">{{ $r->outcome->label() }}</x-badge></p>
                @empty<p class="mt-2 text-muted">No resolutions.</p>@endforelse
            </section>
        </div>
        <section class="card card-pad"><h2 class="text-lg font-semibold">Attendance</h2>
            @php($by = $meeting->attendances->groupBy(fn ($a) => $a->status->value))
            <p class="mt-1 text-sm text-muted">{{ ($by['present'] ?? collect())->count() }} present of {{ $meeting->attendances->count() }}</p>
            @foreach (['present' => 'Present', 'apology' => 'Apologies', 'absent' => 'Absent'] as $key => $label)
                @if (($by[$key] ?? collect())->isNotEmpty())
                    <h3 class="eyebrow mt-4">{{ $label }}</h3>
                    <p class="mt-1 text-sm">{{ $by[$key]->map(fn ($a) => $a->member->name)->sort()->implode(', ') }}</p>
                @endif
            @endforeach
        </section>
    </div>
</x-layouts.app>
