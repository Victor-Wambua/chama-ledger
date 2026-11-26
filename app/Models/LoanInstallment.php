<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoanInstallment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'penalty_applied_on' => 'date',
        ];
    }

    /** @return BelongsTo<Loan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function penaltyDue(): Money
    {
        return Money::cents((int) $this->penalty_cents - (int) $this->penalty_paid_cents);
    }

    public function interestDue(): Money
    {
        return Money::cents((int) $this->interest_cents - (int) $this->interest_paid_cents);
    }

    public function principalDue(): Money
    {
        return Money::cents((int) $this->principal_cents - (int) $this->principal_paid_cents);
    }

    public function outstanding(): Money
    {
        return $this->penaltyDue()->add($this->interestDue())->add($this->principalDue());
    }

    public function isCleared(): bool
    {
        return $this->outstanding()->isZero();
    }
}
