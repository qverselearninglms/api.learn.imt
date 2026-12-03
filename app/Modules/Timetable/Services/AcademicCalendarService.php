<?php

namespace App\Modules\Timetable\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Content\Announcement;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;

/**
 * timetable_workflow.md §5 — read-only view over Academic module data
 * (AcademicSession/Semester) plus Content's "event"-category announcements.
 */
class AcademicCalendarService
{
    /** $session: the caller's own active session (ActiveTermResolver, 2026-10-29); the latest one when none is active. */
    /** $currentSemester: the caller's own semester when it isn't the session's active one (a new student's first semester). */
    public function current(?AcademicSession $session, ?Semester $currentSemester = null): array
    {
        $session ??= AcademicSession::query()->orderByDesc('start_date')->first();

        abort_if($session === null, Response::HTTP_NOT_FOUND, 'No academic session exists yet.');

        $semesters = Semester::query()->where('academic_session_id', $session->id)->orderBy('start_date')->get();
        $currentSemester = $currentSemester !== null && $currentSemester->academic_session_id === $session->id
            ? $currentSemester
            : $semesters->firstWhere('is_active', true);

        return [
            'session' => ['id' => $session->id, 'name' => $session->name, 'startDate' => optional($session->start_date)?->toDateString(), 'endDate' => optional($session->end_date)?->toDateString()],
            'semesters' => $semesters->map(fn(Semester $s) => $this->serializeSemester($s))->values()->all(),
            'currentSemester' => $currentSemester !== null ? $this->serializeSemester($currentSemester) : null,
        ];
    }

    public function sessions(int $page, int $limit): LengthAwarePaginator
    {
        return AcademicSession::query()->orderByDesc('start_date')->paginate($limit, ['*'], 'page', $page);
    }

    public function session(int $id): array
    {
        $session = AcademicSession::query()->findOrFail($id);
        $semesters = Semester::query()->where('academic_session_id', $session->id)->orderBy('start_date')->get();

        return [
            'id' => $session->id,
            'name' => $session->name,
            'startDate' => optional($session->start_date)?->toDateString(),
            'endDate' => optional($session->end_date)?->toDateString(),
            'isActive' => $session->is_active,
            'semesters' => $semesters->map(fn(Semester $s) => $this->serializeSemester($s))->values()->all(),
        ];
    }

    public function activeSession(?AcademicSession $session): AcademicSession
    {
        abort_if($session === null, Response::HTTP_NOT_FOUND, 'No active academic session.');

        return $session;
    }

    public function activeSemester(?Semester $semester): Semester
    {
        abort_if($semester === null, Response::HTTP_NOT_FOUND, 'No active semester.');

        return $semester;
    }

    public function events(int $page, int $limit): LengthAwarePaginator
    {
        return Announcement::query()
            ->where('category', 'event')
            ->where('is_published', true)
            ->orderByDesc('published_at')
            ->paginate($limit, ['*'], 'page', $page);
    }

    private function serializeSemester(Semester $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'startDate' => optional($s->start_date)?->toDateString(),
            'endDate' => optional($s->end_date)?->toDateString(),
            'isActive' => $s->is_active,
            'registrationStart' => optional($s->registration_start)?->toISOString(),
            'registrationEnd' => optional($s->registration_end)?->toISOString(),
        ];
    }
}
