<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Models\Member;

final readonly class MatchResult
{
    private function __construct(public ?Member $member, public ?string $method, public ?string $note) {}

    public static function matched(Member $member, string $method): self
    {
        return new self($member, $method, null);
    }

    public static function unmatched(string $note): self
    {
        return new self(null, null, $note);
    }

    public function isMatch(): bool
    {
        return $this->member !== null;
    }
}
