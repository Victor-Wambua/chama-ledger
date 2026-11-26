<x-layouts.app title="Record a meeting">
    <x-page-header title="Record a meeting" sub="Attendance, minutes and any resolutions." />
    <form method="post" action="{{ route('meetings.store') }}" class="space-y-6" x-data="{ rows: [{ text: '', outcome: 'passed' }] }">
        @csrf
        <section class="card card-pad grid gap-5 sm:grid-cols-2">
            <x-field name="title" label="Title" :value="old('title', 'Monthly meeting')" required />
            <x-field name="held_on" label="Date" type="date" :value="now()->format('Y-m-d')" required />
            <x-field name="venue" label="Venue" span="sm:col-span-2" />
            <div class="field sm:col-span-2"><label for="minutes">Minutes</label><textarea id="minutes" name="minutes" class="textarea" rows="6" maxlength="10000">{{ old('minutes') }}</textarea></div>
        </section>

        <section class="card card-pad">
            <h2 class="text-lg font-semibold">Attendance</h2>
            <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($members as $m)
                    <fieldset class="flex items-center justify-between gap-2 rounded-xl border border-line px-3 py-2">
                        <legend class="sr-only">{{ $m->name }}</legend>
                        <span class="truncate text-sm font-semibold" aria-hidden="true">{{ $m->name }}</span>
                        <select name="attendance[{{ $m->id }}]" class="select !min-h-9 !w-auto" aria-label="Attendance for {{ $m->name }}">
                            <option value="present" selected>Present</option><option value="apology">Apology</option><option value="absent">Absent</option>
                        </select>
                    </fieldset>
                @endforeach
            </div>
        </section>

        <section class="card card-pad">
            <h2 class="text-lg font-semibold">Resolutions</h2>
            <div class="mt-3 space-y-3">
                <template x-for="(row, i) in rows" :key="i">
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <div class="flex-1"><label class="sr-only" :for="'rt' + i">Resolution text</label><input class="input" :id="'rt' + i" :name="'resolutions[' + i + '][text]'" x-model="row.text" maxlength="500" placeholder="e.g. Raise the loan limit to 3x savings"></div>
                        <div><label class="sr-only" :for="'ro' + i">Outcome</label><select class="select" :id="'ro' + i" :name="'resolutions[' + i + '][outcome]'" x-model="row.outcome">@foreach ($outcomes as $o)<option value="{{ $o->value }}">{{ $o->label() }}</option>@endforeach</select></div>
                    </div>
                </template>
            </div>
            <button type="button" class="btn btn-quiet btn-sm mt-3" @click="rows.push({ text: '', outcome: 'passed' })"><x-icon name="plus" :size="16" /> Add resolution</button>
        </section>

        <div class="flex gap-3"><button class="btn btn-primary" type="submit">Save minutes</button><a class="btn btn-quiet" href="{{ route('meetings.index') }}">Cancel</a></div>
    </form>
</x-layouts.app>
