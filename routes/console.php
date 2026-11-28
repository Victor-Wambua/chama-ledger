<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('chama:apply-late-fines')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('chama:loan-checks')->dailyAt('06:15')->withoutOverlapping();
Schedule::command('ledger:verify')->dailyAt('02:00');

// Ask the payments gateway about M-Pesa prompts still waiting for an answer. Does nothing unless GATEWAY_URL and GATEWAY_SECRET_KEY are set.
Schedule::command('chama:reconcile-payments')->everyMinute()->withoutOverlapping();
