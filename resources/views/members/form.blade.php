<x-layouts.app :title="$member->exists ? 'Edit member' : 'Add member'">
    <x-page-header :title="$member->exists ? 'Edit '.$member->name : 'Add a member'" :sub="$member->exists ? 'Member '.$member->member_no.' · '.$member->reference() : 'They will be given the next member number.'" />

    <form method="post" action="{{ $member->exists ? route('members.update', $member) : route('members.store') }}" class="card card-pad max-w-2xl space-y-5">
        @csrf
        @if ($member->exists) @method('PUT') @endif
        <x-field name="name" label="Full name" :value="$member->name" required autocomplete="off" />
        <div class="grid gap-5 sm:grid-cols-2">
            <x-field name="phone" label="Mobile number" :value="App\Support\Phone::display($member->phone)" hint="Used to match their M-Pesa payments. Must be unique in the chama." inputmode="tel" />
            <x-field name="email" label="Email" type="email" :value="$member->email" hint="Optional. Needed if they will sign in." />
        </div>
        <div class="grid gap-5 sm:grid-cols-2">
            <div class="field">
                <label for="role">Role</label>
                <select id="role" name="role" class="select">
                    @foreach ($roles as $r)<option value="{{ $r->value }}" @selected(old('role', $member->role?->value) === $r->value)>{{ $r->label() }}</option>@endforeach
                </select>
                @error('role')<p class="error" role="alert">{{ $message }}</p>@enderror
            </div>
            <x-field name="joined_on" label="Joined on" type="date" :value="optional($member->joined_on)->format('Y-m-d')" required />
        </div>
        <x-field name="password" label="Sign-in password" type="password" autocomplete="new-password" hint="Optional. Set it (10+ characters) together with an email to give this member a login. Leave blank to keep things as they are." />
        @if ($member->exists)
            <label class="flex items-center gap-2"><input type="checkbox" name="active" value="1" @checked(old('active', $member->active)) class="size-4 accent-[var(--primary)]"> Active member</label>
            @error('active')<p class="error" role="alert">{{ $message }}</p>@enderror
        @else
            <input type="hidden" name="active" value="1">
        @endif
        <div class="flex gap-3"><button class="btn btn-primary" type="submit">Save</button><a class="btn btn-quiet" href="{{ route('members.index') }}">Cancel</a></div>
    </form>
</x-layouts.app>
