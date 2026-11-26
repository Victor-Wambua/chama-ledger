<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Fine;

class FineImposed extends ChamaNotification
{
    public function __construct(private readonly Fine $fine) {}

    public function subject(): string
    {
        return 'A fine has been added to your account';
    }

    public function lines(): array
    {
        return ["{$this->fine->reason}: ".kes($this->fine->amount_cents).'.', 'You can pay it with your next contribution.'];
    }
}
