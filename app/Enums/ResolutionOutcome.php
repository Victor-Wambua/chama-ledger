<?php

declare(strict_types=1);

namespace App\Enums;

enum ResolutionOutcome: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Deferred = 'deferred';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
