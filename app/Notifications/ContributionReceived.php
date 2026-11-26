<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Money;

class ContributionReceived extends ChamaNotification
{
    public function __construct(private readonly Money $amount, private readonly string $label, private readonly Money $savings) {}

    public function subject(): string
    {
        return 'Contribution received';
    }

    public function lines(): array
    {
        return ["We received {$this->amount} ({$this->label}).", "Your savings are now {$this->savings}."];
    }
}
