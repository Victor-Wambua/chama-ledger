@props(['label', 'value', 'note' => null, 'icon' => null, 'tone' => null])
<div {{ $attributes->class('card card-pad') }}>
    <div class="flex items-center justify-between gap-2">
        <p class="eyebrow">{{ $label }}</p>
        @if ($icon)<span class="text-primary"><x-icon :name="$icon" :size="18" /></span>@endif
    </div>
    <p @class(['figure mt-2 whitespace-nowrap text-2xl font-semibold', 'text-bad' => $tone === 'bad'])>{{ $value }}</p>
    @if ($note)<p class="mt-1 text-sm text-muted">{{ $note }}</p>@endif
    {{ $slot }}
</div>
