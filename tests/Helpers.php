<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Chama;
use App\Models\Member;
use App\Models\User;

/**
 * A chama with the four officer roles filled and a handful of ordinary members.
 *
 * @param  array<string, mixed>  $rules
 * @return array{chama: Chama, chair: Member, treasurer: Member, secretary: Member, members: list<Member>}
 */
function chamaWithOfficers(array $rules = [], int $ordinary = 3): array
{
    $chama = Chama::factory()->create($rules);
    $make = fn (Role $role): Member => tap(
        Member::factory()->for($chama)->role($role)->create(),
        fn (Member $m) => $m->update(['user_id' => User::factory()->create(['email' => "{$m->role->value}-{$m->id}@chama.example"])->id]),
    );

    return [
        'chama' => $chama,
        'chair' => $make(Role::Chairperson),
        'treasurer' => $make(Role::Treasurer),
        'secretary' => $make(Role::Secretary),
        'members' => array_map(fn () => $make(Role::Member), range(1, $ordinary)),
    ];
}
