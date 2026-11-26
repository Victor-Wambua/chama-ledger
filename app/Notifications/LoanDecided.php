<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Loan;

class LoanDecided extends ChamaNotification
{
    public function __construct(private readonly Loan $loan, private readonly bool $approved) {}

    public function subject(): string
    {
        return $this->approved ? 'Your loan was approved' : 'Your loan application was declined';
    }

    public function lines(): array
    {
        $amount = kes($this->loan->principal_cents);

        return $this->approved
            ? ["Your application for {$amount} has been approved by the officials.", 'The treasurer will pay it out soon.']
            : ["Your application for {$amount} was not approved.", 'Please speak to an official for the reason.'];
    }
}
