<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('chama:apply-late-fines')->dailyAt('06:00')->withoutOverlapping();
