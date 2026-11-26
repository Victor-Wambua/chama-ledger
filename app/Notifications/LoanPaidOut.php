<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Loan;

class LoanPaidOut extends ChamaNotification
{
    public function __construct(private readonly Loan $loan) {}

    public function subject(): string
    {
        return 'Your loan has been paid out';
    }

    public function lines(): array
    {
        $first = $this->loan->installments->first();

        return [
            'Your loan of '.kes($this->loan->principal_cents).' has been paid out.',
            $first ? 'Your first instalment is '.kes($first->principal_cents + $first->interest_cents).' on '.$first->due_on->format('j M Y').'.' : '',
        ];
    }
}
