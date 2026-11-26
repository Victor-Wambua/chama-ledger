<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountCode;
use App\Enums\LoanStatus;
use App\Enums\SlotStatus;
use App\Ledger\LedgerService;
use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\Loan;
use App\Models\MgrSlot;
use App\Reports\CashBook;
use App\Rotation\RotationService;
use Carbon\CarbonImmutable;
use Illuminate\View\View;

/** The page every member can open: where the group's money is, in plain view. */
class GroupController extends Controller
{
    public function __invoke(Chama $chama, LedgerService $ledger, CashBook $cashBook, LoanService $loans, RotationService $rotation): View
    {
        $today = CarbonImmutable::today();
        $open = Loan::query()->with('installments')->where('chama_id', $chama->id)->whereIn('status', [LoanStatus::Active->value, LoanStatus::Defaulted->value])->get();

        return view('group', [
            'trial' => $ledger->trialBalance($chama),
            'cashbook' => $cashBook->entries($chama, 40),
            'upcoming' => MgrSlot::query()->with('member')->where('chama_id', $chama->id)->where('status', SlotStatus::Scheduled->value)->orderBy('position')->limit(6)->get(),
            'pot' => $rotation->potSize($chama),
            'potBalance' => $ledger->balance($chama, AccountCode::MerryGoRoundPot),
            'loanCount' => $open->count(),
            'arrearsCount' => $open->filter(fn (Loan $l) => $loans->daysOverdue($l, $today) > 0)->count(),
        ]);
    }
}
