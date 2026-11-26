<?php

declare(strict_types=1);

namespace App\Enums;

enum ContributionKind: string
{
    case Savings = 'savings';
    case MerryGoRound = 'merry_go_round';

    public function label(): string
    {
        return match ($this) {
            self::Savings => 'Savings',
            self::MerryGoRound => 'Merry-go-round',
        };
    }
}
