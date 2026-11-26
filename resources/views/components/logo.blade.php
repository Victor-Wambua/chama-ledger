@props(['size' => 32])
{{-- Chama Ledger mark: a circle of members around a balanced pair of ledger lines. --}}
<svg width="{{ $size }}" height="{{ $size }}" viewBox="0 0 32 32" role="img" aria-label="Chama Ledger" {{ $attributes }}>
    <rect width="32" height="32" rx="9" fill="var(--primary)"/>
    @foreach (range(0, 7) as $i)
        @php($a = deg2rad($i * 45 - 90))
        <circle cx="{{ round(16 + 10.5 * cos($a), 2) }}" cy="{{ round(16 + 10.5 * sin($a), 2) }}" r="1.9" fill="var(--accent)"/>
    @endforeach
    <path d="M11 14h10M11 18h10" stroke="var(--on-primary)" stroke-width="2.2" stroke-linecap="round"/>
</svg>
