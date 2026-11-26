<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountCode;
use App\Enums\SwapStatus;
use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\MgrSlot;
use App\Models\MgrSwapRequest;
use App\Notifications\Notifier;
use App\Notifications\PotPaidOut;
use App\Rotation\RotationException;
use App\Rotation\RotationService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class RotationController extends Controller
{
    public function index(Request $request, Chama $chama, RotationService $rotation, LedgerService $ledger): View
    {
        $slots = MgrSlot::query()->with('member')->where('chama_id', $chama->id)->orderBy('position')->get();

        return view('rotation.index', [
            'slots' => $slots,
            'next' => $rotation->nextSlot($chama),
            'pot' => $rotation->potSize($chama),
            'potBalance' => $ledger->balance($chama, AccountCode::MerryGoRoundPot),
            'swaps' => MgrSwapRequest::query()->with(['slot.member', 'withSlot.member', 'requester'])->where('chama_id', $chama->id)->orderByRaw("status = 'pending' desc")->orderByDesc('id')->limit(20)->get(),
            'mySlot' => $slots->first(fn (MgrSlot $s) => $s->member_id === $request->user()->member->id),
            'hasPaid' => $slots->contains(fn (MgrSlot $s) => $s->paid_on !== null),
        ]);
    }

    public function generate(Request $request, Chama $chama, RotationService $rotation): RedirectResponse
    {
        Gate::authorize('manage-rotation');
        $d = $request->validate(['first_month' => ['required', 'date_format:Y-m'], 'draw' => ['nullable', 'in:order,random']]);

        try {
            $slots = $rotation->generate($chama, CarbonImmutable::createFromFormat('!Y-m', $d['first_month']), ($d['draw'] ?? 'order') === 'random' ? random_int(1, 2_000_000_000) : null);
        } catch (RotationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Rotation drawn for {$slots->count()} members.");
    }

    public function payout(Request $request, MgrSlot $slot, RotationService $rotation, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('record-money');

        try {
            $slot = $rotation->payout($slot, $request->user()->member, CarbonImmutable::today(), $request->user());
        } catch (RotationException $e) {
            return back()->with('error', $e->getMessage());
        }

        $notifier->send($slot->member, new PotPaidOut(Money::cents((int) $slot->paid_cents), $slot->payout_month->format('F Y')));

        return back()->with('status', 'Pot paid out.');
    }

    public function requestSwap(Request $request, Chama $chama, RotationService $rotation): RedirectResponse
    {
        $d = $request->validate(['with_slot_id' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:160']]);
        $me = $request->user()->member;
        $mine = MgrSlot::query()->where('chama_id', $chama->id)->where('member_id', $me->id)->first();
        $theirs = MgrSlot::query()->where('chama_id', $chama->id)->find($d['with_slot_id']);

        if ($mine === null || $theirs === null) {
            return back()->with('error', 'Choose a turn to swap with.');
        }

        try {
            $rotation->requestSwap($mine, $theirs, $me, $d['reason'] ?? null);
        } catch (RotationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Swap requested. The chairperson will decide.');
    }

    public function decideSwap(Request $request, MgrSwapRequest $swap, RotationService $rotation): RedirectResponse
    {
        Gate::authorize('manage-rotation');
        $d = $request->validate(['decision' => ['required', 'in:approve,reject']]);

        try {
            $swap = $rotation->decideSwap($swap, $request->user()->member, $d['decision'] === 'approve');
        } catch (RotationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', $swap->status === SwapStatus::Approved ? 'Swap approved. The two turns have changed hands.' : 'Swap declined.');
    }
}
