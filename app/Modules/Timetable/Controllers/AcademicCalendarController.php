<?php

namespace App\Modules\Timetable\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\Content\Announcement;
use App\Models\User;
use App\Modules\Timetable\Services\AcademicCalendarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AcademicCalendarController extends Controller
{
    public function __construct(private readonly AcademicCalendarService $calendar)
    {
    }

    public function current(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $majorProgramId = $this->majorProgramParam($request);

        return response()->json($this->calendar->current(
            $this->terms()->sessionForUser($user, $majorProgramId),
            $this->terms()->semesterForUser($user, $majorProgramId),
        ));
    }

    public function sessions(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $paginator = $this->calendar->sessions((int) $request->integer('page', 1), $limit);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(AcademicSession $s) => [
                'id' => $s->id, 'name' => $s->name,
                'startDate' => optional($s->start_date)?->toDateString(),
                'endDate' => optional($s->end_date)?->toDateString(),
                'isActive' => $s->is_active,
            ])->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    public function session(Request $request, int $id): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->calendar->session($id)]);
    }

    public function activeSession(Request $request): JsonResponse
    {
        $s = $this->calendar->activeSession($this->terms()->sessionForUser($this->authenticatedUser($request), $this->majorProgramParam($request)));

        return response()->json(['data' => [
            'id' => $s->id, 'name' => $s->name,
            'startDate' => optional($s->start_date)?->toDateString(),
            'endDate' => optional($s->end_date)?->toDateString(),
            'isActive' => $s->is_active,
        ]]);
    }

    public function activeSemester(Request $request): JsonResponse
    {
        $s = $this->calendar->activeSemester($this->terms()->semesterForUser($this->authenticatedUser($request), $this->majorProgramParam($request)));

        return response()->json(['data' => [
            'id' => $s->id, 'name' => $s->name,
            'startDate' => optional($s->start_date)?->toDateString(),
            'endDate' => optional($s->end_date)?->toDateString(),
            'isActive' => $s->is_active,
            'registrationStart' => optional($s->registration_start)?->toISOString(),
            'registrationEnd' => optional($s->registration_end)?->toISOString(),
        ]]);
    }

    public function events(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        $limit = min(max((int) $request->integer('limit', 20), 1), 100);
        $paginator = $this->calendar->events((int) $request->integer('page', 1), $limit);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(Announcement $a) => [
                'id' => $a->id, 'title' => $a->title, 'content' => $a->content,
                'publishedAt' => optional($a->published_at)?->toISOString(),
                'expiresAt' => optional($a->expires_at)?->toISOString(),
            ])->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    /** The caller's own session/semester (2026-10-29): sessions run per major program. */
    private function terms(): \App\Modules\Academic\Services\ActiveTermResolver
    {
        return app(\App\Modules\Academic\Services\ActiveTermResolver::class);
    }

    private function majorProgramParam(Request $request): ?int
    {
        return $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null;
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }
}
