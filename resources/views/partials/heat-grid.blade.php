@php
    $glyph = ['paid' => '✓', 'late' => 'L', 'partial' => '½', 'missed' => '✕', 'due' => '·', 'none' => '–'];
    $word = ['paid' => 'paid on time', 'late' => 'paid late', 'partial' => 'part paid', 'missed' => 'not paid', 'due' => 'due, not yet late', 'none' => 'not a member this month'];
@endphp
@if (count($grid['rows']) === 0)
    <x-empty icon="users" title="No members yet" body="Add members and record their first contribution to see the grid fill in." />
@else
<div class="grid-wrap" tabindex="0" role="region" aria-label="Contribution grid, members by month">
    <table class="heat">
        <thead>
            <tr>
                <th class="who" scope="col"><span class="sr-only">Member</span></th>
                @foreach ($grid['periods'] as $p)
                    <th scope="col" title="{{ App\Support\Period::label($p) }}">{{ App\Support\Period::short($p) }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($grid['rows'] as $row)
                <tr>
                    <th scope="row" class="who" title="{{ $row['member']->name }}">{{ $row['member']->name }}</th>
                    @foreach ($grid['periods'] as $p)
                        @php($c = $row['cells'][$p])
                        <td class="cell cell-{{ $c['state'] }}" title="{{ $row['member']->name }}, {{ App\Support\Period::label($p) }}: {{ $word[$c['state']] }}@if ($c['state'] !== 'none') ({{ kes($c['paid']) }} of {{ kes($c['expected']) }})@endif"><span aria-hidden="true">{{ $glyph[$c['state']] }}</span><span class="sr-only">{{ $word[$c['state']] }}</span></td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<ul class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm text-muted" aria-label="Legend">
    @foreach (['paid', 'late', 'partial', 'missed', 'due', 'none'] as $s)
        <li class="flex items-center gap-2"><span class="heat"><span class="cell cell-{{ $s }} inline-grid size-6 place-items-center rounded-md text-xs font-extrabold" aria-hidden="true">{{ $glyph[$s] }}</span></span> {{ ucfirst($word[$s]) }}</li>
    @endforeach
</ul>
@endif
