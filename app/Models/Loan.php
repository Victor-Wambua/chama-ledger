<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LoanMethod;
use App\Enums\LoanStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Loan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'method' => LoanMethod::class,
            'status' => LoanStatus::class,
            'applied_on' => 'date',
            'disbursed_on' => 'date',
            'settled_on' => 'date',
            'defaulted_on' => 'date',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Chama, $this> */
    public function chama(): BelongsTo
    {
        return $this->belongsTo(Chama::class);
    }

    /** @return HasMany<LoanApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(LoanApproval::class);
    }

    /** @return HasMany<LoanInstallment, $this> */
    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('number');
    }

    /** @return HasMany<LoanRepayment, $this> */
    public function repayments(): HasMany
    {
        return $this->hasMany(LoanRepayment::class)->orderBy('paid_on')->orderBy('id');
    }

    public function principal(): Money
    {
        return Money::cents((int) $this->principal_cents);
    }

    /** Principal still to be repaid: what is on the books as "loans receivable". */
    public function outstandingPrincipal(): Money
    {
        $paid = (int) $this->installments->sum('principal_paid_cents');
        $scheduled = (int) $this->installments->sum('principal_cents');

        return Money::cents($scheduled - $paid);
    }

    /** Everything still owed on the schedule: principal, interest and penalties. */
    public function outstandingTotal(): Money
    {
        $total = 0;
        foreach ($this->installments as $i) {
            $total += $i->outstanding()->cents;
        }

        return Money::cents($total);
    }

    public function nextInstallment(): ?LoanInstallment
    {
        return $this->installments->first(fn (LoanInstallment $i): bool => ! $i->isCleared());
    }
}
