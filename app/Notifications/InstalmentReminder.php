<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\LoanInstallment;

class InstalmentReminder extends ChamaNotification
{
    public function __construct(private readonly LoanInstallment $installment) {}

    public function subject(): string
    {
        return 'Loan instalment due soon';
    }

    public function lines(): array
    {
        return ['Your loan instalment of '.kes($this->installment->outstanding()).' is due on '.$this->installment->due_on->format('j M Y').'.', 'Pay by M-Pesa and use your reference when you do.'];
    }
}
