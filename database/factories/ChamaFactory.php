<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\LoanMethod;
use App\Ledger\ChartOfAccounts;
use App\Models\Chama;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Chama> */
class ChamaFactory extends Factory
{
    protected $model = Chama::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Sample Chama',
            'currency' => 'KES',
            'contribution_cents' => 100_000,      // KES 1,000 a month
            'mgr_contribution_cents' => 0,
            'contribution_due_day' => 10,
            'fine_grace_days' => 5,
            'late_fine_cents' => 10_000,          // KES 100
            'loan_interest_bps' => 1_000,         // 10% a month
            'loan_method' => LoanMethod::Flat,
            'loan_limit_multiple' => 3,
            'loan_max_term_months' => 12,
            'loan_penalty_bps' => 500,            // 5% of an overdue instalment
            'loan_default_after_days' => 90,
            'approvals_required' => 2,
            'cycle_length_months' => 12,
            'cycle_started_on' => '2026-01-01',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Chama $chama) => ChartOfAccounts::seed($chama));
    }
}
