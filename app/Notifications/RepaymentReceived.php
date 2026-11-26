<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\LoanRepayment;
use App\Support\Money;

class RepaymentReceived extends ChamaNotification
{
    public function __construct(private readonly LoanRepayment $repayment, private readonly Money $remaining) {}

    public function subject(): string
    {
        return 'Loan repayment received';
    }

    public function lines(): array
    {
        return [
            'We received '.kes($this->repayment->amount_cents).' towards your loan.',
            $this->remaining->isZero() ? 'Your loan is now fully paid. Thank you.' : "You still owe {$this->remaining}.",
        ];
    }
}
