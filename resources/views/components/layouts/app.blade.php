<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1f5e4b">
    <title>{{ isset($title) ? $title.' · ' : '' }}Chama Ledger</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
@php
    $nav = [
        ['dashboard', 'Home', 'home', true],
        ['statement.mine', 'My statement', 'file', true],
        ['loans.index', 'Loans', 'loan', true],
        ['rotation.index', 'Merry-go-round', 'rotate', true],
        ['group', 'Group books', 'chart', true],
        ['meetings.index', 'Meetings', 'calendar', true],
        ['contributions.index', 'Contributions', 'coins', $me->isOfficial()],
        ['mpesa.index', 'M-Pesa', 'phone', $me->isOfficial()],
        ['fines.index', 'Fines', 'scale', $me->isOfficial()],
        ['expenses.index', 'Expenses', 'receipt', $me->isOfficial()],
        ['members.index', 'Members', 'users', $me->isOfficial()],
        ['ledger.index', 'Ledger', 'book', $me->isOfficial()],
    ];
    $pending = $unmatchedCount ?? null;
@endphp
<a class="skip-link" href="#main">Skip to content</a>
<header class="site sticky top-0 z-30 border-b border-line bg-surface/95 backdrop-blur" x-data="{ open: false }" @keydown.escape.window="open = false">
    <div class="container-app flex h-16 items-center gap-3">
        <a href="{{ route('dashboard') }}" class="flex items-center gap-2.5 no-underline" aria-label="Chama Ledger home">
            <x-logo :size="34" />
            <span class="leading-tight">
                <span class="font-display block text-lg font-semibold text-ink">Chama Ledger</span>
                <span class="block max-w-[11rem] truncate text-xs text-muted sm:max-w-none">{{ $chama->name }}</span>
            </span>
        </a>
        <div class="ml-auto flex items-center gap-2">
            <span class="hidden text-sm text-muted sm:block">{{ $me->name }} <x-badge tone="primary">{{ $me->role->label() }}</x-badge></span>
            <button type="button" class="btn btn-quiet btn-sm lg:hidden" @click="open = !open" :aria-expanded="open" aria-controls="site-nav" aria-label="Menu">
                <x-icon name="menu" :size="18" /> Menu
            </button>
        </div>
    </div>
    <nav id="site-nav" class="site border-t border-line lg:block" :class="open ? 'block' : 'hidden'" aria-label="Main">
        <div class="container-app flex flex-col gap-1 py-2 lg:flex-row lg:flex-wrap">
            @foreach ($nav as [$route, $label, $icon, $show])
                @if ($show)
                    <a href="{{ route($route) }}" class="nav-link" @if (request()->routeIs(Str::before($route, '.').'.*') || request()->routeIs($route)) aria-current="page" @endif>
                        <x-icon :name="$icon" :size="18" /> {{ $label }}
                    </a>
                @endif
            @endforeach
            @can('manage-rules')
                <a href="{{ route('settings.edit') }}" class="nav-link" @if (request()->routeIs('settings.*')) aria-current="page" @endif><x-icon name="settings" :size="18" /> Rules</a>
            @endcan
            <form method="post" action="{{ route('logout') }}" class="lg:ml-auto">@csrf
                <button class="nav-link w-full cursor-pointer" type="submit"><x-icon name="logout" :size="18" /> Sign out</button>
            </form>
        </div>
    </nav>
</header>

<main id="main" class="container-app py-6 sm:py-8">
    <x-flash />
    {{ $slot }}
</main>

<footer class="site container-app pb-10 pt-4 text-sm text-muted">
    <p>Chama Ledger is a portfolio build running on synthetic sample data. Amounts are in Kenyan shillings.</p>
</footer>
</body>
</html>
