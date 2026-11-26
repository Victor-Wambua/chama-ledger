<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Loans\LoanService;
use App\Models\Chama;
use App\Models\LoanInstallment;
use App\Notifications\InstalmentReminder;
use App\Notifications\Notifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class RunLoanDailyChecks extends Command
{
    protected $signature = 'chama:loan-checks {--date= : Run as if today were this date (YYYY-MM-DD)}';

    protected $description = 'Add penalties to overdue instalments, flag loans in default, and remind members whose instalment falls due in three days.';

    public function handle(LoanService $loans, Notifier $notifier): int
    {
        $today = $this->option('date') ? CarbonImmutable::parse((string) $this->option('date')) : CarbonImmutable::today();

        foreach (Chama::query()->get() as $chama) {
            $penalised = $loans->applyOverduePenalties($chama, $today);
            $defaults = $loans->flagDefaults($chama, $today);

            $reminded = 0;
            $due = LoanInstallment::query()->with('loan.member')
                ->whereHas('loan', fn ($q) => $q->where('chama_id', $chama->id)->where('status', 'active'))
                ->whereDate('due_on', $today->addDays(3)->toDateString())->get();
            foreach ($due as $installment) {
                if (! $installment->isCleared()) {
                    $notifier->send($installment->loan->member, new InstalmentReminder($installment));
                    $reminded++;
                }
            }

            $this->line("{$chama->name}: {$penalised} penalty(ies), ".count($defaults)." default(s) flagged, {$reminded} reminder(s) sent");
        }

        return self::SUCCESS;
    }
}
