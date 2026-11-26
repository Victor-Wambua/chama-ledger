<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contributions\ComplianceGrid;
use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\ContributionKind;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Member;
use App\Notifications\ContributionReceived;
use App\Notifications\Notifier;
use App\Rules\KesAmount;
use App\Support\Money;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ContributionController extends Controller
{
    public function index(Chama $chama, ComplianceGrid $grid): View
    {
        Gate::authorize('see-books');

        return view('contributions.index', [
            'grid' => $grid->build($chama, CarbonImmutable::today(), 12),
            'members' => Member::query()->where('chama_id', $chama->id)->where('active', true)->orderBy('member_no')->get(),
            'recent' => Contribution::query()->with('member')->where('chama_id', $chama->id)->orderByDesc('paid_on')->orderByDesc('id')->limit(40)->get(),
            'kinds' => ContributionKind::cases(),
        ]);
    }

    public function store(Request $request, Chama $chama, ContributionService $svc, LedgerService $ledger, Notifier $notifier): RedirectResponse
    {
        Gate::authorize('record-money');

        $d = $request->validate([
            'member_id' => ['required', 'integer'],
            'amount' => ['required', new KesAmount],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'kind' => ['required', Rule::enum(ContributionKind::class)],
            'method' => ['required', Rule::in(['cash', 'mpesa', 'bank'])],
            'reference' => ['nullable', 'string', 'max:60'],
            'period' => ['nullable', 'date_format:Y-m'],
        ]);

        $member = Member::query()->where('chama_id', $chama->id)->findOrFail($d['member_id']);
        $amount = Money::parse($d['amount']);

        try {
            $rows = $svc->record(
                $chama, $member, $amount, CarbonImmutable::parse($d['paid_on']), ContributionKind::from($d['kind']),
                $d['method'], $d['reference'] ?? null, $d['period'] ?? null, $request->user(),
            );
        } catch (LedgerException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $label = $rows->map(fn (Contribution $c) => Period::label($c->period))->unique()->implode(', ');
        $notifier->send($member, new ContributionReceived($amount, $label, $ledger->balance($chama, AccountCode::MemberSavings, $member->id)));

        return redirect()->route('contributions.index')->with('status', "Recorded {$amount} from {$member->name} for {$label}.");
    }

    public function void(Request $request, Contribution $contribution, ContributionService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);

        try {
            $svc->void($contribution, $data['reason'], $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Payment voided. The original entry stays in the ledger with a reversing entry beside it.');
    }
}
