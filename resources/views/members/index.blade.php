<x-layouts.app title="Members">
    <x-page-header title="Members" :sub="count($members).' people in '.$chama->name.'. Each has a number that doubles as their M-Pesa reference.'">
        @can('manage-members')<a class="btn btn-primary" href="{{ route('members.create') }}"><x-icon name="plus" :size="18" /> Add member</a>@endcan
    </x-page-header>

    <div class="card">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">No.</th><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Phone</th><th scope="col" class="r">Savings</th><th scope="col" class="r">Loan owed</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                @foreach ($members as $m)
                    <tr @class(['opacity-60' => ! $m->active])>
                        <td class="num">{{ $m->member_no }}</td>
                        <td><span class="font-semibold">{{ $m->name }}</span>@unless ($m->active) <x-badge>Inactive</x-badge>@endunless<br><span class="text-xs text-muted">{{ $m->reference() }}</span></td>
                        <td>@if ($m->role->isOfficial())<x-badge tone="primary">{{ $m->role->label() }}</x-badge>@else<span class="text-muted">Member</span>@endif</td>
                        <td class="num">{{ App\Support\Phone::display($m->phone) ?: '—' }}</td>
                        <td class="r num">{{ kes($savings[$m->id] ?? 0) }}</td>
                        <td class="r num">{{ isset($owed[$m->id]) && $owed[$m->id]->isPositive() ? kes($owed[$m->id]) : '—' }}</td>
                        <td class="r whitespace-nowrap">
                            <a class="btn btn-quiet btn-sm" href="{{ route('statement.show', $m) }}">Statement</a>
                            @can('manage-members')<a class="btn btn-quiet btn-sm" href="{{ route('members.edit', $m) }}">Edit</a>@endcan
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-layouts.app>
