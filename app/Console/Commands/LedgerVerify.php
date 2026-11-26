<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ledger\LedgerService;
use App\Models\Chama;
use Illuminate\Console\Command;

class LedgerVerify extends Command
{
    protected $signature = 'ledger:verify';

    protected $description = 'Check that every journal entry balances and the trial balance nets to zero.';

    public function handle(LedgerService $ledger): int
    {
        $bad = 0;
        foreach (Chama::query()->get() as $chama) {
            $problems = $ledger->verify($chama);
            $bad += count($problems);
            $this->line($problems === [] ? "{$chama->name}: OK" : "{$chama->name}: ".count($problems).' problem(s)');
            foreach ($problems as $p) {
                $this->error(" - {$p}");
            }
        }

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }
}
