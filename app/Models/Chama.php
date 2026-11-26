<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LoanMethod;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ChamaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Chama extends Model
{
    /** @use HasFactory<ChamaFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'loan_method' => LoanMethod::class,
            'cycle_started_on' => 'date',
        ];
    }

    /** @return HasMany<Member, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function contribution(): Money
    {
        return Money::cents((int) $this->contribution_cents);
    }

    public function mgrContribution(): Money
    {
        return Money::cents((int) $this->mgr_contribution_cents);
    }

    public function lateFine(): Money
    {
        return Money::cents((int) $this->late_fine_cents);
    }

    /** The day a month's contribution is due, e.g. 2026-03-10 for "2026-03". */
    public function dueDate(string $period): CarbonImmutable
    {
        $first = CarbonImmutable::createFromFormat('!Y-m', $period);
        $day = min((int) $this->contribution_due_day, $first->daysInMonth);

        return $first->day($day);
    }

    /** The last day on which a month's contribution can still be paid without a fine. */
    public function graceEnds(string $period): CarbonImmutable
    {
        return $this->dueDate($period)->addDays((int) $this->fine_grace_days);
    }
}
