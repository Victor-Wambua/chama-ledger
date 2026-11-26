@props(['tone' => null])
<span {{ $attributes->class(['badge', 'badge-ok' => $tone === 'ok', 'badge-warn' => $tone === 'warn', 'badge-bad' => $tone === 'bad', 'badge-primary' => $tone === 'primary']) }}>{{ $slot }}</span>
