<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Fines\FineService;
use App\Models\Chama;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ApplyLateFines extends Command
{
    protected $signature = 'chama:apply-late-fines {--date= : Run as if today were this date (YYYY-MM-DD)}';

    protected $description = 'Fine members who missed the contribution deadline. Safe to run daily: one fine per member per month.';

    public function handle(FineService $fines): int
    {
        $today = $this->option('date') ? CarbonImmutable::parse((string) $this->option('date')) : CarbonImmutable::today();
        $total = 0;

        foreach (Chama::query()->get() as $chama) {
            $count = $fines->applyLateContributionFines($chama, $today);
            $this->line("{$chama->name}: {$count} late fine(s) applied");
            $total += $count;
        }

        $this->info("Done. {$total} fine(s) in total.");

        return self::SUCCESS;
    }
}
