<?php

declare(strict_types=1);

namespace App\Enums;

enum Role: string
{
    case Chairperson = 'chairperson';
    case Treasurer = 'treasurer';
    case Secretary = 'secretary';
    case Member = 'member';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Officials may approve loans and see the full books. */
    public function isOfficial(): bool
    {
        return $this !== self::Member;
    }
}
