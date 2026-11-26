<?php

declare(strict_types=1);

namespace App\Meetings;

use App\Enums\Attendance;
use App\Enums\ResolutionOutcome;
use App\Models\Chama;
use App\Models\Meeting;
use App\Models\Member;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class MeetingService
{
    /**
     * @param  array<int, Attendance>  $attendance  member id => status; members left out are recorded as absent
     * @param  list<array{text: string, outcome: ResolutionOutcome}>  $resolutions
     */
    public function record(Chama $chama, Member $recorder, CarbonInterface $heldOn, string $title, ?string $venue, ?string $minutes, array $attendance, array $resolutions): Meeting
    {
        return DB::transaction(function () use ($chama, $recorder, $heldOn, $title, $venue, $minutes, $attendance, $resolutions): Meeting {
            $meeting = Meeting::query()->create([
                'chama_id' => $chama->id,
                'held_on' => $heldOn->toDateString(),
                'title' => $title,
                'venue' => $venue,
                'minutes' => $minutes,
                'recorded_by' => $recorder->id,
            ]);

            $members = Member::query()->where('chama_id', $chama->id)->where('active', true)->pluck('id');
            foreach ($members as $id) {
                $meeting->attendances()->create(['member_id' => $id, 'status' => $attendance[$id] ?? Attendance::Absent]);
            }

            foreach ($resolutions as $n => $r) {
                $meeting->resolutions()->create(['number' => $n + 1, 'text' => $r['text'], 'outcome' => $r['outcome']]);
            }

            return $meeting;
        });
    }
}
