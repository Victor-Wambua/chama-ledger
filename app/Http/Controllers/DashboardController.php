<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contributions\ComplianceGrid;
use App\Enums\AccountCode;
use App\Enums\LoanStatus;
use App\Enums\MpesaStatus;
use App\Enums\SwapStatus;
use App\Ledger\LedgerService;
use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\Loan;
use App\Models\MgrSwapRequest;
use App\Models\MpesaTransaction;
use App\Reports\StatementBuilder;
use App\Rotation\RotationService;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        Chama $chama,
        LedgerService $ledger,
        ComplianceGrid $grid,
        LoanService $loans,
        StatementBuilder $statements,
        RotationService $rotation,
    ): View {
        $me = $request->user()->member;
        $today = CarbonImmutable::today();

        $cash = $ledger->balance($chama, AccountCode::Cash);
        $savings = $ledger->balance($chama, AccountCode::MemberSavings);
        $lent = $ledger->balance($chama, AccountCode::LoansReceivable);
        $earned = $ledger->balance($chama, AccountCode::InterestIncome)->add($ledger->balance($chama, AccountCode::FineIncome));

        $trend = [];
        foreach (Period::range($today->subMonthsNoOverflow(11), $today) as $period) {
            $end = CarbonImmutable::createFromFormat('!Y-m', $period)->endOfMonth();
            $trend[] = ['label' => Period::short($period), 'value' => $ledger->balance($chama, AccountCode::Cash, null, $end)->cents];
        }

        $attention = [];
        if ($me->isOfficial()) {
            $toDecide = Loan::query()->where('chama_id', $chama->id)->where('status', LoanStatus::Applied->value)
                ->where('member_id', '!=', $me->id)
                ->whereDoesntHave('approvals', fn ($q) => $q->where('member_id', $me->id))->count();
            $toPay = $me->role->value === 'treasurer' ? Loan::query()->where('chama_id', $chama->id)->where('status', LoanStatus::Approved->value)->count() : 0;
            $unmatched = MpesaTransaction::query()->where('chama_id', $chama->id)->where('status', MpesaStatus::Unmatched->value)->count();
            $swaps = $me->role->value === 'chairperson' ? MgrSwapRequest::query()->where('chama_id', $chama->id)->where('status', SwapStatus::Pending->value)->count() : 0;
            $arrears = Loan::query()->with('installments')->where('chama_id', $chama->id)->whereIn('status', [LoanStatus::Active->value, LoanStatus::Defaulted->value])->get()
                ->filter(fn (Loan $l) => $loans->daysOverdue($l, $today) > 0)->count();

            $attention = array_filter([
                $toDecide ? ['icon' => 'scale', 'text' => "{$toDecide} loan ".($toDecide === 1 ? 'application needs' : 'applications need').' your decision', 'url' => route('loans.index')] : null,
                $toPay ? ['icon' => 'wallet', 'text' => "{$toPay} approved ".($toPay === 1 ? 'loan is' : 'loans are').' waiting to be paid out', 'url' => route('loans.index')] : null,
                $unmatched ? ['icon' => 'phone', 'text' => "{$unmatched} M-Pesa ".($unmatched === 1 ? 'payment is' : 'payments are').' waiting to be matched to a member', 'url' => route('mpesa.unmatched')] : null,
                $swaps ? ['icon' => 'rotate', 'text' => "{$swaps} merry-go-round swap ".($swaps === 1 ? 'request needs' : 'requests need').' your decision', 'url' => route('rotation.index')] : null,
                $arrears ? ['icon' => 'alert', 'text' => "{$arrears} ".($arrears === 1 ? 'loan is' : 'loans are').' behind on repayments', 'url' => route('loans.index')] : null,
            ]);
        }

        return view('dashboard', [
            'cash' => $cash,
            'savings' => $savings,
            'lent' => $lent,
            'earned' => $earned,
            'lentPct' => $savings->isPositive() ? min(100, intdiv($lent->cents * 100, $savings->cents)) : 0,
            'grid' => $grid->build($chama, $today, 12),
            'trend' => $trend,
            'attention' => array_values($attention),
            'mine' => $statements->build($chama, $me, $today),
            'nextSlot' => $rotation->nextSlot($chama)?->load('member'),
            'pot' => $rotation->potSize($chama),
            'today' => $today,
        ]);
    }
}
