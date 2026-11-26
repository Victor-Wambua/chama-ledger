<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountCode;
use App\Enums\LoanStatus;
use App\Enums\Role;
use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\Loan;
use App\Models\Member;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MemberController extends Controller
{
    public function index(Chama $chama, LedgerService $ledger): View
    {
        Gate::authorize('see-books');

        return view('members.index', [
            'members' => Member::query()->where('chama_id', $chama->id)->orderByDesc('active')->orderBy('member_no')->get(),
            'savings' => $ledger->memberBalances($chama, AccountCode::MemberSavings),
            'owed' => $ledger->memberBalances($chama, AccountCode::LoansReceivable),
        ]);
    }

    public function create(Chama $chama): View
    {
        Gate::authorize('manage-members');

        return view('members.form', [
            'member' => new Member(['member_no' => (int) Member::query()->where('chama_id', $chama->id)->max('member_no') + 1, 'joined_on' => now(), 'role' => Role::Member, 'active' => true]),
            'roles' => Role::cases(),
        ]);
    }

    public function store(Request $request, Chama $chama): RedirectResponse
    {
        Gate::authorize('manage-members');
        $data = $this->validated($request, $chama, null);

        $member = Member::query()->create([
            'chama_id' => $chama->id,
            'member_no' => (int) Member::query()->where('chama_id', $chama->id)->max('member_no') + 1,
            'name' => $data['name'],
            'phone' => Phone::normalise($data['phone'] ?? null),
            'email' => $data['email'] ?? null,
            'role' => $data['role'],
            'joined_on' => $data['joined_on'],
            'active' => true,
        ]);
        $this->syncLogin($member, $data);

        return redirect()->route('members.index')->with('status', "{$member->name} added as member {$member->member_no}. Their M-Pesa reference is {$member->reference()}.");
    }

    public function edit(Member $member): View
    {
        Gate::authorize('manage-members');

        return view('members.form', ['member' => $member, 'roles' => Role::cases()]);
    }

    public function update(Request $request, Chama $chama, Member $member): RedirectResponse
    {
        Gate::authorize('manage-members');
        $data = $this->validated($request, $chama, $member);

        $deactivating = $member->active && ! $request->boolean('active');
        if ($deactivating) {
            if (Loan::query()->where('member_id', $member->id)->whereIn('status', [LoanStatus::Active->value, LoanStatus::Defaulted->value, LoanStatus::Approved->value])->exists()) {
                throw ValidationException::withMessages(['active' => 'This member has a loan that is not settled, so they cannot be made inactive yet.']);
            }
        }

        $member->update([
            'name' => $data['name'],
            'phone' => Phone::normalise($data['phone'] ?? null),
            'email' => $data['email'] ?? null,
            'role' => $data['role'],
            'joined_on' => $data['joined_on'],
            'active' => $request->boolean('active'),
        ]);
        $this->syncLogin($member, $data);

        return redirect()->route('members.index')->with('status', "{$member->name} updated.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Chama $chama, ?Member $member): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', function (string $attr, mixed $value, \Closure $fail) use ($chama, $member): void {
                if ($value === null || $value === '') {
                    return;
                }
                $canonical = Phone::normalise((string) $value);
                if ($canonical === null) {
                    $fail('Enter a Kenyan mobile number, like 0700 000 001.');
                } elseif (Member::query()->where('chama_id', $chama->id)->where('phone', $canonical)->where('id', '!=', $member->id ?? 0)->exists()) {
                    $fail('Another member already uses this number. M-Pesa matching needs numbers to be unique.');
                }
            }],
            'email' => ['nullable', 'email', 'max:160'],
            'role' => ['required', Rule::enum(Role::class)],
            'joined_on' => ['required', 'date'],
            'password' => ['nullable', 'string', 'min:10', 'max:100'],
        ]);

        $role = Role::from($data['role']);
        if ($role !== Role::Member) {
            $holder = Member::query()->where('chama_id', $chama->id)->where('role', $role->value)->where('active', true)->where('id', '!=', $member->id ?? 0)->first();
            if ($holder !== null) {
                throw ValidationException::withMessages(['role' => "{$holder->name} is already the {$role->label()}. Change their role first."]);
            }
        }
        $data['role'] = $role;

        return $data;
    }

    /** Create or update the member's sign-in when an email and password are given. */
    /** @param array<string, mixed> $data */
    private function syncLogin(Member $member, array $data): void
    {
        if (empty($data['email']) || empty($data['password'])) {
            return;
        }

        $user = $member->user_id ? User::query()->find($member->user_id) : null;
        $taken = User::query()->where('email', $data['email'])->where('id', '!=', $user->id ?? 0)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['email' => 'That email already has an account.']);
        }

        if ($user === null) {
            $user = User::query()->create(['name' => $member->name, 'email' => $data['email'], 'password' => Hash::make($data['password'])]);
            $member->update(['user_id' => $user->id]);
        } else {
            $user->update(['name' => $member->name, 'email' => $data['email'], 'password' => Hash::make($data['password'])]);
        }
    }
}
