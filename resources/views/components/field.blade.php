@props(['name', 'label', 'hint' => null, 'type' => 'text', 'value' => null, 'required' => false, 'span' => ''])
@php($id = 'f-'.str_replace(['[', ']', '.'], '-', $name))
<div class="field {{ $span }}">
    <label for="{{ $id }}">{{ $label }}@if ($required)<span class="text-bad" aria-hidden="true"> *</span>@endif</label>
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" value="{{ old($name, $value) }}"
        @if ($required) required @endif
        @if ($hint) aria-describedby="{{ $id }}-hint" @endif
        @error($name) aria-invalid="true" aria-describedby="{{ $id }}-err" @enderror
        {{ $attributes->class('input') }}>
    @if ($hint)<p id="{{ $id }}-hint" class="hint">{{ $hint }}</p>@endif
    @error($name)<p id="{{ $id }}-err" class="error" role="alert">{{ $message }}</p>@enderror
</div>
