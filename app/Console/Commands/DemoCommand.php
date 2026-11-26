<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\JournalEntry;
use Database\Seeders\TumainiChamaSeeder;
use Illuminate\Console\Command;

class DemoCommand extends Command
{
    protected $signature = 'chama:demo {--fresh : Wipe the database first}';

    protected $description = "Load the synthetic \"Tumaini Women's Chama\": 24 members and 18 months of history. All data is made up.";

    public function handle(LedgerService $ledger): int
    {
        if ($this->option('fresh')) {
            $this->call('migrate:fresh', ['--force' => true]);
        } elseif (Chama::query()->exists()) {
            $this->error('This database already has a chama. Run `php artisan chama:demo --fresh` to wipe it and start over.');

            return self::FAILURE;
        }

        $this->info('Building 18 months of synthetic history (this takes a few seconds)...');
        $started = microtime(true);
        $this->callSilent('db:seed', ['--class' => TumainiChamaSeeder::class, '--force' => true]);

        $chama = Chama::query()->firstOrFail();
        $problems = $ledger->verify($chama);
        if ($problems !== []) {
            $this->error('The generated ledger failed its own check:');
            foreach ($problems as $p) {
                $this->line(" - {$p}");
            }

            return self::FAILURE;
        }

        $entries = JournalEntry::query()->count();
        $this->info(sprintf('Done in %.1fs: %d journal entries, ledger check passed.', microtime(true) - $started, $entries));
        $this->newLine();
        $this->line('Run `php artisan serve` and open http://localhost:8000. The login page has one-click demo buttons.');
        $this->line('Or sign in as: wanjiru.kamau@tumaini.example (chairperson), achieng.otieno@tumaini.example (treasurer),');
        $this->line('njeri.mutua@tumaini.example (secretary), any other member the same way. Password for all: demo-password');

        return self::SUCCESS;
    }
}
