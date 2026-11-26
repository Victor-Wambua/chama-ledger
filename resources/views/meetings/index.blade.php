<x-layouts.app title="Meetings">
    <x-page-header title="Meetings" sub="Minutes, who came, and what was decided. Kept so the group's memory does not live in one person's phone.">
        @can('record-minutes')<a class="btn btn-primary" href="{{ route('meetings.create') }}"><x-icon name="plus" :size="18" /> Record a meeting</a>@endcan
    </x-page-header>
    <section class="card">
        @if ($meetings->isEmpty())
            <x-empty icon="calendar" title="No meetings recorded" body="After your next meeting, the secretary can record attendance, minutes and resolutions here." />
        @else
            <ul class="divide-y divide-line">
                @foreach ($meetings as $m)
                    <li><a href="{{ route('meetings.show', $m) }}" class="flex flex-wrap items-center gap-3 px-5 py-4 text-ink no-underline hover:bg-surface-2">
                        <span class="grid size-12 place-items-center rounded-xl bg-surface-2 text-center leading-tight"><span class="text-xs font-bold uppercase text-muted">{{ $m->held_on->format('M') }}</span><span class="figure text-lg font-semibold">{{ $m->held_on->format('j') }}</span></span>
                        <span class="min-w-0 flex-1"><span class="font-semibold">{{ $m->title }}</span><br><span class="text-sm text-muted">{{ $m->held_on->format('Y') }}@if ($m->venue) · {{ $m->venue }}@endif</span></span>
                        <span class="text-sm text-muted">{{ $m->present_count }}/{{ $memberCount }} present · {{ $m->resolutions_count }} {{ Str::plural('resolution', $m->resolutions_count) }}</span>
                    </a></li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layouts.app>
