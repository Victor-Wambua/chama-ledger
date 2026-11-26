<?php

declare(strict_types=1);

namespace App\Enums;

/** The chart of accounts every chama starts with. */
enum AccountCode: string
{
    case Cash = '1000';
    case LoansReceivable = '1100';
    case FinesReceivable = '1200';
    case MemberSavings = '2000';
    case MerryGoRoundPot = '2100';
    case UnidentifiedReceipts = '2900';
    case InterestIncome = '4000';
    case FineIncome = '4100';
    case Expenses = '5000';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash and M-Pesa',
            self::LoansReceivable => 'Loans receivable',
            self::FinesReceivable => 'Fines receivable',
            self::MemberSavings => 'Member savings',
            self::MerryGoRoundPot => 'Merry-go-round pot',
            self::UnidentifiedReceipts => 'Unidentified receipts',
            self::InterestIncome => 'Loan interest income',
            self::FineIncome => 'Fines and penalties income',
            self::Expenses => 'Group expenses',
        };
    }

    public function type(): AccountType
    {
        return match ($this) {
            self::Cash, self::LoansReceivable, self::FinesReceivable => AccountType::Asset,
            self::MemberSavings, self::MerryGoRoundPot, self::UnidentifiedReceipts => AccountType::Liability,
            self::InterestIncome, self::FineIncome => AccountType::Income,
            self::Expenses => AccountType::Expense,
        };
    }
}
