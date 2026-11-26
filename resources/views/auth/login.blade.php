<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1f5e4b">
    <title>Sign in · Chama Ledger</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="mx-auto grid min-h-screen max-w-5xl items-center gap-8 px-4 py-10 lg:grid-cols-2 lg:gap-14">
    <section aria-labelledby="pitch">
        <div class="flex items-center gap-3">
            <x-logo :size="48" />
            <p class="font-display text-2xl font-semibold">Chama Ledger</p>
        </div>
        <h1 id="pitch" class="mt-8 text-3xl font-semibold sm:text-4xl">Every shilling written down once, where everyone can see it.</h1>
        <p class="mt-4 max-w-md text-lg text-muted">Books for chamas: contributions, loans, merry-go-round turns and M-Pesa payments, in one record that does not leave when the treasurer does.</p>
        <ul class="mt-6 space-y-2 text-muted">
            <li class="flex gap-2"><span class="text-primary"><x-icon name="shield" :size="20" /></span> A record of every change. Mistakes are corrected, never erased.</li>
            <li class="flex gap-2"><span class="text-primary"><x-icon name="scale" :size="20" /></span> Loans need two officials. No one approves their own.</li>
            <li class="flex gap-2"><span class="text-primary"><x-icon name="file" :size="20" /></span> Every member can see their own statement.</li>
        </ul>
    </section>

    <section class="card card-pad" aria-labelledby="signin">
        <h2 id="signin" class="text-xl font-semibold">Sign in</h2>
        <form method="post" action="{{ route('login.store') }}" class="mt-4 space-y-4" novalidate>
            @csrf
            <x-field name="email" label="Email" type="email" autocomplete="username" required />
            <x-field name="password" label="Password" type="password" autocomplete="current-password" required />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="remember" value="1" class="size-4 accent-[var(--primary)]"> Keep me signed in on this device</label>
            <button class="btn btn-primary w-full" type="submit">Sign in</button>
        </form>

        @if ($demoMembers->isNotEmpty())
            <div class="mt-8 border-t border-line pt-6">
                <h3 class="text-base font-semibold">Try the demo chama</h3>
                <p class="mt-1 text-sm text-muted">Synthetic sample data for “Tumaini Women's Chama”. Pick a role to look around.</p>
                <div class="mt-3 grid gap-2 sm:grid-cols-2">
                    @foreach ($demoMembers as $m)
                        <form method="post" action="{{ route('demo-login', $m->id) }}">@csrf
                            <button class="btn btn-quiet w-full justify-between text-left" type="submit">
                                <span>{{ $m->name }}</span><x-badge tone="primary">{{ $m->role->label() }}</x-badge>
                            </button>
                        </form>
                    @endforeach
                </div>
            </div>
        @endif
    </section>
</main>
</body>
</html>
