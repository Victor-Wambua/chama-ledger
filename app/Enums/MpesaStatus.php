<?php

declare(strict_types=1);

namespace App\Enums;

enum MpesaStatus: string
{
    case Matched = 'matched';
    case Unmatched = 'unmatched';
    case Ignored = 'ignored';
}
