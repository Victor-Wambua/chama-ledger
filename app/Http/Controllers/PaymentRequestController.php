<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PaymentRequestStatus;
use App\Ledger\LedgerException;
use App\Models\Chama;
use App\Models\Member;
use App\Models\PaymentRequest;
use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\PaymentRequestService;
use App\Rules\KesAmount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;

class PaymentRequestController extends Controller
{
    public function index(Chama $chama): View
    {
        Gate::authorize('see-books');

        $months = [];
        $cursor = CarbonImmutable::today()->startOfMonth();
        for ($i = 0; $i < 6; $i++) {
            $months[$cursor->format('Y-m')] = $cursor->format('F Y');
            $cursor = $cursor->subMonthNoOverflow();
        }

        return view('mpesa.prompts', [
            'configured' => (string) config('services.mpesa_gateway.url') !== '' && (string) config('services.mpesa_gateway.secret_key') !== '',
            'requests' => PaymentRequest::query()->with('member')->where('chama_id', $chama->id)->orderByDesc('id')->limit(30)->get(),
            'members' => Member::query()->where('chama_id', $chama->id)->where('active', true)->whereNotNull('phone')->orderBy('member_no')->get(),
            'months' => $months,
        ]);
    }

    public function store(Request $request, Chama $chama, PaymentRequestService $svc): RedirectResponse
    {
        Gate::authorize('record-money');

        $d = $request->validate([
            'member_id' => ['required', 'integer'],
            'amount' => ['required', new KesAmount],
            'period' => ['nullable', 'date_format:Y-m'],
        ]);
        $member = Member::query()->where('chama_id', $chama->id)->findOrFail($d['member_id']);

        try {
            $pr = $svc->request($chama, $member, Money::parse($d['amount']), $d['period'] ?? null, $request->user());
        } catch (LedgerException|InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (GatewayException $e) {
            return redirect()->route('mpesa.prompts.index')->with('error', $e->getMessage());
        }

        return redirect()->route('mpesa.prompts.index')->with('status', $this->afterSend($pr));
    }

    public function check(Request $request, PaymentRequest $prompt, PaymentRequestService $svc): RedirectResponse
    {
        Gate::authorize('record-money');

        try {
            $svc->refresh($prompt);
        } catch (GatewayException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', $this->afterCheck($prompt->refresh()));
    }

    public function checkAll(PaymentRequestService $svc): RedirectResponse
    {
        Gate::authorize('record-money');

        try {
            $outcomes = $svc->reconcileWatched();
        } catch (GatewayException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Checked '.count($outcomes).' request(s) with the gateway.');
    }

    public function dismiss(Request $request, PaymentRequest $prompt, PaymentRequestService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate(['reason' => ['required', 'string', 'max:160']]);

        try {
            $svc->dismiss($prompt, $d['reason'], $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Set aside. Nothing was added to the books.');
    }

    private function afterSend(PaymentRequest $pr): string
    {
        return match ($pr->status) {
            PaymentRequestStatus::Posted => 'Paid and posted to the books.',
            PaymentRequestStatus::Failed => 'The prompt did not go through. Nothing was added to the books.',
            PaymentRequestStatus::Review => 'The gateway is holding this payment. Nothing was added to the books.',
            default => "Prompt sent to {$pr->member->name}'s phone. It is posted to the books only when the gateway confirms it, which can take up to a minute after they approve.",
        };
    }

    private function afterCheck(PaymentRequest $pr): string
    {
        return match ($pr->status) {
            PaymentRequestStatus::Posted => 'Confirmed and posted to the books.',
            PaymentRequestStatus::Pending => 'Still waiting for M-Pesa. Nothing is posted until the gateway says it succeeded.',
            PaymentRequestStatus::Failed => 'The prompt did not go through. Nothing was added to the books.',
            default => 'The gateway is holding this payment for a person. Nothing was added to the books.',
        };
    }
}
