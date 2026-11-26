<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Models\Chama;
use App\Models\Member;
use App\Support\Phone;
use Illuminate\Support\Collection;

/**
 * Works out whose money a payment is. Automatic matching is deliberately
 * conservative: money is only booked to a member when the evidence is
 * unambiguous. Everything else goes to a human.
 *
 *   1. the payer's phone number (any common spelling) equals exactly one member's;
 *   2. the account reference follows the convention CHAMA-<member no>.
 *
 * If both are present and point at different members, it is a conflict (for
 * example someone paying on a relative's behalf) and a human decides.
 */
final class MemberMatcher
{
    public function match(Chama $chama, ?string $phone, ?string $accountRef): MatchResult
    {
        $byPhone = $this->byPhone($chama, $phone);
        $byRef = $this->byReference($chama, $accountRef);

        if ($byPhone->count() > 1) {
            return MatchResult::unmatched('This phone number belongs to more than one member.');
        }

        $phoneMember = $byPhone->first();
        if ($phoneMember !== null && $byRef !== null && $phoneMember->id !== $byRef->id) {
            return MatchResult::unmatched("Phone points to {$phoneMember->name} but the reference points to {$byRef->name}.");
        }
        if ($phoneMember !== null) {
            return MatchResult::matched($phoneMember, 'phone');
        }
        if ($byRef !== null) {
            return MatchResult::matched($byRef, 'account_ref');
        }

        return MatchResult::unmatched($accountRef !== null && $accountRef !== '' ? "No member found for phone or reference \"{$accountRef}\"." : 'No member found for this phone number.');
    }

    /**
     * Likely members for a payer name, best first. Used only as a hint in the
     * unmatched queue; never to book money automatically.
     *
     * @return list<array{member: Member, score: int}>
     */
    public function suggest(Chama $chama, ?string $payerName, int $limit = 3): array
    {
        if ($payerName === null || trim($payerName) === '') {
            return [];
        }

        $needle = $this->normaliseName($payerName);
        $scored = [];
        foreach (Member::query()->where('chama_id', $chama->id)->where('active', true)->get() as $member) {
            similar_text($needle, $this->normaliseName($member->name), $percent);
            if ($percent >= 60) {
                $scored[] = ['member' => $member, 'score' => (int) round($percent)];
            }
        }
        usort($scored, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, $limit);
    }

    /** @return Collection<int, Member> */
    private function byPhone(Chama $chama, ?string $phone): Collection
    {
        $canonical = Phone::normalise($phone);
        if ($canonical === null) {
            return new Collection;
        }

        return Member::query()->where('chama_id', $chama->id)->where('active', true)->where('phone', $canonical)->get();
    }

    private function byReference(Chama $chama, ?string $ref): ?Member
    {
        if ($ref === null || ! preg_match('/^\s*CHAMA[\s\-_#.:]*0*(\d{1,6})\s*$/i', $ref, $m)) {
            return null;
        }

        return Member::query()->where('chama_id', $chama->id)->where('active', true)->where('member_no', (int) $m[1])->first();
    }

    private function normaliseName(string $name): string
    {
        $words = preg_split('/\s+/', mb_strtolower(trim($name))) ?: [];
        sort($words);

        return implode(' ', $words);
    }
}
