<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Attendance;
use App\Enums\ResolutionOutcome;
use App\Meetings\MeetingService;
use App\Models\Chama;
use App\Models\Meeting;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MeetingController extends Controller
{
    public function index(Chama $chama): View
    {
        return view('meetings.index', [
            'meetings' => Meeting::query()->withCount([
                'attendances as present_count' => fn ($q) => $q->where('status', Attendance::Present->value),
                'resolutions',
            ])->where('chama_id', $chama->id)->orderByDesc('held_on')->get(),
            'memberCount' => Member::query()->where('chama_id', $chama->id)->where('active', true)->count(),
        ]);
    }

    public function create(Chama $chama): View
    {
        Gate::authorize('record-minutes');

        return view('meetings.create', [
            'members' => Member::query()->where('chama_id', $chama->id)->where('active', true)->orderBy('member_no')->get(),
            'outcomes' => ResolutionOutcome::cases(),
        ]);
    }

    public function store(Request $request, Chama $chama, MeetingService $svc): RedirectResponse
    {
        Gate::authorize('record-minutes');
        $d = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'held_on' => ['required', 'date', 'before_or_equal:today'],
            'venue' => ['nullable', 'string', 'max:160'],
            'minutes' => ['nullable', 'string', 'max:10000'],
            'attendance' => ['array'],
            'attendance.*' => [Rule::enum(Attendance::class)],
            'resolutions' => ['array', 'max:30'],
            'resolutions.*.text' => ['nullable', 'string', 'max:500'],
            'resolutions.*.outcome' => ['nullable', Rule::enum(ResolutionOutcome::class)],
        ]);

        $attendance = [];
        foreach ($d['attendance'] ?? [] as $memberId => $status) {
            $attendance[(int) $memberId] = Attendance::from($status);
        }
        $resolutions = [];
        foreach ($d['resolutions'] ?? [] as $r) {
            if (trim((string) ($r['text'] ?? '')) !== '') {
                $resolutions[] = ['text' => trim($r['text']), 'outcome' => ResolutionOutcome::from($r['outcome'] ?? 'passed')];
            }
        }

        $meeting = $svc->record($chama, $request->user()->member, CarbonImmutable::parse($d['held_on']), $d['title'], $d['venue'] ?? null, $d['minutes'] ?? null, $attendance, $resolutions);

        return redirect()->route('meetings.show', $meeting)->with('status', 'Minutes saved.');
    }

    public function show(Meeting $meeting): View
    {
        $meeting->load(['attendances.member', 'resolutions']);

        return view('meetings.show', ['meeting' => $meeting]);
    }
}
