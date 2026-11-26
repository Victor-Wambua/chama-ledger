<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Money;

class PotPaidOut extends ChamaNotification
{
    public function __construct(private readonly Money $amount, private readonly string $month) {}

    public function subject(): string
    {
        return 'Merry-go-round payout';
    }

    public function lines(): array
    {
        return ["It was your turn in {$this->month}. The pot of {$this->amount} has been paid to you."];
    }
}
