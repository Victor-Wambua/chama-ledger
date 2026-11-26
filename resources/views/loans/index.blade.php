<x-layouts.app title="Loans">
    <x-page-header title="Loans" :sub="$me->isOfficial() ? 'All loans from the group fund. Two officials must approve each one; nobody approves their own.' : 'Your loans from the group fund.'">
        <a class="btn btn-primary" href="{{ route('loans.create') }}"><x-icon name="plus" :size="18" /> Apply for a loan</a>
    </x-page-header>

    <p class="mb-5 text-muted">Rules: {{ number_format($chama->loan_interest_bps / 100, 2) }}% a month, {{ strtolower($chama->loan_method->label()) }}; up to {{ $chama->loan_limit_multiple }}× savings; at most {{ $chama->loan_max_term_months }} months. You can borrow up to <strong class="num text-ink">{{ kes($available) }}</strong> today.</p>

    <section class="card">
        @if ($loans->isEmpty())
            <x-empty icon="loan" title="No loans yet" body="When a member applies, the application appears here for the officials to review." />
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Borrower</th><th scope="col" class="r">Amount</th><th scope="col">Terms</th><th scope="col" class="r">Still owed</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead>
                    <tbody>
                    @foreach ($loans as $l)
                        @php($days = $loanService->daysOverdue($l, $today))
                        <tr>
                            <td><span class="font-semibold">{{ $l->member->name }}</span><br><span class="text-xs text-muted">Applied {{ $l->applied_on->format('j M Y') }}</span></td>
                            <td class="r num">{{ kes($l->principal_cents) }}</td>
                            <td class="text-sm">{{ $l->term_months }} mo · {{ number_format($l->interest_bps / 100, 2) }}%<br><span class="text-muted">{{ $l->method->label() }}</span></td>
                            <td class="r num">{{ $l->status->isOutstanding() ? kes($l->outstandingTotal()) : '—' }}</td>
                            <td>
                                @if ($l->status === App\Enums\LoanStatus::Defaulted)<x-badge tone="bad">In default</x-badge>
                                @elseif ($days > 0)<x-badge tone="bad">{{ $days }} days late</x-badge>
                                @elseif ($l->status === App\Enums\LoanStatus::Applied)<x-badge tone="warn">{{ $l->approvals->where('decision', 'approve')->count() }}/{{ $chama->approvals_required }} approvals</x-badge>
                                @elseif ($l->status === App\Enums\LoanStatus::Settled)<x-badge tone="ok">Settled</x-badge>
                                @elseif ($l->status === App\Enums\LoanStatus::Rejected)<x-badge>Rejected</x-badge>
                                @else<x-badge tone="primary">{{ $l->status->label() }}</x-badge>@endif
                            </td>
                            <td class="r"><a class="btn btn-quiet btn-sm" href="{{ route('loans.show', $l) }}">Open</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.app>
