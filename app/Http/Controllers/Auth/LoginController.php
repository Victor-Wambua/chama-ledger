<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        $demo = config('chama.demo_logins') && ! app()->isProduction()
            ? Member::query()->whereNotNull('user_id')->whereIn('role', ['chairperson', 'treasurer', 'secretary'])->orderBy('member_no')->get()
                ->concat(Member::query()->whereNotNull('user_id')->where('role', 'member')->orderBy('member_no')->limit(1)->get())
            : collect();

        return view('auth.login', ['demoMembers' => $demo]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'These details do not match our records.']);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    /** One-click sign-in for the synthetic demo chama only. Disabled unless CHAMA_DEMO_LOGINS=true outside production. */
    public function demo(Request $request, int $id): RedirectResponse
    {
        abort_unless(config('chama.demo_logins') && ! app()->isProduction(), 404);

        $target = Member::query()->whereNotNull('user_id')->findOrFail($id);
        Auth::loginUsingId((int) $target->user_id);
        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
