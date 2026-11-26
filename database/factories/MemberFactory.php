<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Role;
use App\Models\Chama;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Member> */
class MemberFactory extends Factory
{
    protected $model = Member::class;

    private static int $counter = 0;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $n = ++self::$counter;

        return [
            'chama_id' => Chama::factory(),
            'member_no' => $n,
            'name' => "Member {$n}",
            'phone' => '+2547'.str_pad((string) $n, 8, '0', STR_PAD_LEFT),
            'email' => "member{$n}@chama.example",
            'role' => Role::Member,
            'joined_on' => '2026-01-01',
            'active' => true,
        ];
    }

    public function role(Role $role): static
    {
        return $this->state(['role' => $role]);
    }
}
