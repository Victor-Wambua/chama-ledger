<?php

declare(strict_types=1);

namespace App\Providers;

use App\Ledger\LedgerService;
use App\Models\Contribution;
use App\Models\Expense;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\MgrSlot;
use App\Models\MpesaTransaction;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LedgerService::class);
    }

    public function boot(): void
    {
        // Journal entries remember what produced them, by a short stable name.
        Relation::morphMap([
            'contribution' => Contribution::class,
            'expense' => Expense::class,
            'fine' => Fine::class,
            'loan' => Loan::class,
            'loan_repayment' => LoanRepayment::class,
            'mgr_slot' => MgrSlot::class,
            'mpesa_transaction' => MpesaTransaction::class,
        ]);
    }
}
