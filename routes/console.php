<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('chama:apply-late-fines')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('chama:loan-checks')->dailyAt('06:15')->withoutOverlapping();
Schedule::command('ledger:verify')->dailyAt('02:00');
