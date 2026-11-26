<?php

declare(strict_types=1);

namespace App\Support;

/** Kenyan mobile numbers in one canonical form: +254 followed by nine digits. */
final class Phone
{
    /**
     * Accepts 0712 345 678, 712345678, 254712345678, +254-712-345-678 and the
     * same for the 01xx range. Returns null when the number is not a Kenyan mobile.
     */
    public static function normalise(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        $national = match (true) {
            str_starts_with($digits, '254') && strlen($digits) === 12 => substr($digits, 3),
            str_starts_with($digits, '0') && strlen($digits) === 10 => substr($digits, 1),
            strlen($digits) === 9 => $digits,
            default => null,
        };

        if ($national === null || ! preg_match('/^[17]\d{8}$/', $national)) {
            return null;
        }

        return '+254'.$national;
    }

    /** 0700 000 001 style, for display. */
    public static function display(?string $canonical): string
    {
        if ($canonical === null || ! preg_match('/^\+254(\d{3})(\d{3})(\d{3})$/', $canonical, $m)) {
            return (string) $canonical;
        }

        return "0{$m[1]} {$m[2]} {$m[3]}";
    }
}
