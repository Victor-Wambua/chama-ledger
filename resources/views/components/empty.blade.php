@props(['icon' => 'inbox', 'title', 'body' => null])
<div {{ $attributes->class('empty') }}>
    <x-icon :name="$icon" :size="40" />
    <h3 class="mt-3 text-lg font-semibold">{{ $title }}</h3>
    @if ($body)<p class="mx-auto mt-1 max-w-md text-muted">{{ $body }}</p>@endif
    @if (trim((string) $slot) !== '')<div class="mt-4">{{ $slot }}</div>@endif
</div>
