<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\LoanStatus;
use App\Enums\Role;
use App\Models\Loan;
use App\Models\LoanApproval;
use App\Models\User;

/**
 * Who may do what to a loan. The LoanService enforces the same rules again, so
 * a bug in a controller cannot bypass them; the policy is for the UI and the
 * 403, the service is for the books.
 */
class LoanPolicy
{
    public function view(User $user, Loan $loan): bool
    {
        $member = $user->member;

        return $member !== null && $member->chama_id === $loan->chama_id
            && ($member->isOfficial() || $member->id === $loan->member_id);
    }

    /** An official, who is not the borrower, who has not already voted, on a loan awaiting a decision. */
    public function decide(User $user, Loan $loan): bool
    {
        $member = $user->member;

        return $member !== null
            && $member->chama_id === $loan->chama_id
            && $member->active
            && $member->isOfficial()
            && $member->id !== $loan->member_id
            && $loan->status === LoanStatus::Applied
            && ! LoanApproval::query()->where('loan_id', $loan->id)->where('member_id', $member->id)->exists();
    }

    public function disburse(User $user, Loan $loan): bool
    {
        $member = $user->member;

        return $member !== null
            && $member->chama_id === $loan->chama_id
            && $member->role === Role::Treasurer
            && $member->id !== $loan->member_id
            && $loan->status === LoanStatus::Approved;
    }

    public function repay(User $user, Loan $loan): bool
    {
        $member = $user->member;

        return $member !== null
            && $member->chama_id === $loan->chama_id
            && $member->role === Role::Treasurer
            && $loan->status->isOutstanding();
    }
}
