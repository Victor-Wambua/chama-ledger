<?php

declare(strict_types=1);

namespace App\Enums;

enum Attendance: string
{
    case Present = 'present';
    case Apology = 'apology';
    case Absent = 'absent';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
