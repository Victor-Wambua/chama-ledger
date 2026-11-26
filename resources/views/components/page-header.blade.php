@props(['title', 'sub' => null])
<div class="mb-6 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="text-2xl font-semibold sm:text-3xl">{{ $title }}</h1>
        @if ($sub)<p class="mt-1 max-w-2xl text-muted">{{ $sub }}</p>@endif
    </div>
    @if (trim((string) $slot) !== '')<div class="no-print flex flex-wrap items-center gap-2">{{ $slot }}</div>@endif
</div>
