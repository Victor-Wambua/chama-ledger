<?php

declare(strict_types=1);

namespace App\Enums;

enum FineKind: string
{
    case LateContribution = 'late_contribution';
    case MeetingAbsence = 'meeting_absence';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::LateContribution => 'Late contribution',
            self::MeetingAbsence => 'Missed meeting',
            self::Other => 'Other',
        };
    }
}
