<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\FineKind;
use App\Fines\FineService;
use App\Ledger\LedgerException;
use App\Models\Chama;
use App\Models\Fine;
use App\Models\Member;
use App\Notifications\FineImposed;
use App\Notifications\Notifier;
use App\Rules\KesAmount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class FineController extends Controller
{
    public function index(Chama $chama): View
    {
        Gate::authorize('see-books');

        return view('fines.index', [
            'fines' => Fine::query()->with('member')->where('chama_id', $chama->id)->orderByRaw("status = 'unpaid' desc")->orderByDesc('imposed_on')->orderByDesc('id')->limit(100)->get(),
            'members' => Member::query()->where('chama_id', $chama->id)->where('active', true)->orderBy('member_no')->get(),
            'kinds' => [FineKind::MeetingAbsence, FineKind::Other],
        ]);
    }

    public function store(Request $request, Chama $chama, FineService $fines, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate([
            'member_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in([FineKind::MeetingAbsence->value, FineKind::Other->value])],
            'amount' => ['required', new KesAmount],
            'reason' => ['required', 'string', 'max:160'],
        ]);

        $member = Member::query()->where('chama_id', $chama->id)->findOrFail($d['member_id']);
        $fine = $fines->impose($chama, $member, FineKind::from($d['kind']), Money::parse($d['amount']), $d['reason'], CarbonImmutable::today(), by: $request->user());
        $notifier->send($member, new FineImposed($fine));

        return back()->with('status', "Fine of {$fine->outstanding()} recorded against {$member->name}.");
    }

    public function pay(Request $request, Fine $fine, FineService $fines): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate(['amount' => ['required', new KesAmount]]);

        try {
            $fines->pay($fine, Money::parse($d['amount']), CarbonImmutable::today(), $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Fine payment recorded.');
    }

    public function waive(Request $request, Fine $fine, FineService $fines): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate(['reason' => ['required', 'string', 'max:160']]);

        try {
            $fines->waive($fine, $d['reason'], $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Fine waived.');
    }
}
