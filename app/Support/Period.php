<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Months are identified as "2026-03" throughout. */
final class Period
{
    public static function of(CarbonInterface $date): string
    {
        return $date->format('Y-m');
    }

    /** @return list<string> inclusive, oldest first */
    public static function range(CarbonInterface $from, CarbonInterface $to): array
    {
        $out = [];
        $cursor = CarbonImmutable::instance($from)->startOfMonth();
        $end = CarbonImmutable::instance($to)->startOfMonth();
        while ($cursor <= $end) {
            $out[] = $cursor->format('Y-m');
            $cursor = $cursor->addMonthNoOverflow();
        }

        return $out;
    }

    public static function label(string $period): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period)->format('M Y');
    }

    public static function short(string $period): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period)->format('M');
    }
}
