<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Member;
use App\Models\User;

class MemberPolicy
{
    /** A member sees their own statement; officials see anyone's in their chama. */
    public function viewStatement(User $user, Member $subject): bool
    {
        $me = $user->member;

        return $me !== null && $me->chama_id === $subject->chama_id && ($me->isOfficial() || $me->id === $subject->id);
    }
}
