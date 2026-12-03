<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\Semester;
use App\Models\User;
use App\Modules\Academic\Requests\CreateSemesterRequest;
use App\Modules\Academic\Requests\UpdateSemesterRequest;
use App\Modules\Academic\Services\AcademicService;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class SemesterController extends Controller
{
    public function __construct(
        private readonly AcademicService $academic,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = Semester::query();
        if ($request->filled('academicSessionId')) {
            $query->where('academic_session_id', $request->integer('academicSessionId'));
        }

        return response()->json(['data' => $query->orderByDesc('start_date')->get()->map(fn(Semester $s) => $this->serialize($s))->values()->all()]);
    }

    /** The caller's own active semester (2026-10-29); ?majorProgramId= picks another major program's. */
    public function active(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $semester = app(\App\Modules\Academic\Services\ActiveTermResolver::class)
            ->semesterForUser($user, $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null);
        abort_if($semester === null, \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND, 'No active semester.');

        return response()->json(['data' => $this->serialize($semester)]);
    }

    public function show(Request $request, Semester $semester): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->serialize($semester)]);
    }

    public function store(CreateSemesterRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $semester = Semester::query()->create([
            'academic_session_id' => $payload['academicSessionId'],
            'name' => $payload['name'],
            'start_date' => $payload['startDate'],
            'end_date' => $payload['endDate'],
            'is_active' => false,
            'registration_start' => $payload['registrationStart'] ?? null,
            'registration_end' => $payload['registrationEnd'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Semester', 'entityId' => $semester->id, 'newValues' => $payload]);
        Log::info('Semester created', ['semesterId' => $semester->id, 'adminId' => $admin->id]);

        // isActive is created false and then routed through activateSemester()
        // rather than written directly — that's the only path that deactivates
        // every other semester in a transaction and checks the semester's
        // session is the active one, preserving both invariants.
        if ($payload['isActive'] ?? false) {
            $semester = $this->academic->activateSemester($semester, $admin);
        }

        // Curriculum offerings (2026-11-25): the session's courses for this term, from the curriculum.
        app(\App\Modules\Course\Services\CurriculumOfferingService::class)->generateForNewSemester($semester);

        return response()->json(['data' => $this->serialize($semester)], Response::HTTP_CREATED);
    }

    public function update(UpdateSemesterRequest $request, Semester $semester): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $semester->only(['academic_session_id', 'name', 'start_date', 'end_date', 'registration_start', 'registration_end']);

        $semester->update(array_filter([
            'academic_session_id' => $payload['academicSessionId'] ?? null,
            'name' => $payload['name'] ?? null,
            'start_date' => $payload['startDate'] ?? null,
            'end_date' => $payload['endDate'] ?? null,
            'registration_start' => array_key_exists('registrationStart', $payload) ? $payload['registrationStart'] : null,
            'registration_end' => array_key_exists('registrationEnd', $payload) ? $payload['registrationEnd'] : null,
        ], static fn ($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Semester', 'entityId' => $semester->id, 'oldValues' => $old, 'newValues' => $payload]);

        // isActive goes through activation (one active semester per scope).
        if (array_key_exists('isActive', $payload) && (bool) $payload['isActive'] !== (bool) $semester->fresh()->is_active) {
            $payload['isActive'] ? $this->academic->activateSemester($semester->fresh(), $admin) : $this->academic->deactivateSemester($semester->fresh(), $admin);
        }

        return response()->json(['data' => $this->serialize($semester->fresh())]);
    }

    public function activate(Request $request, Semester $semester): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $updated = $this->academic->activateSemester($semester, $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function destroy(Request $request, Semester $semester): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->academic->deleteSemester($semester, $admin);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    private function serialize(Semester $s): array
    {
        return [
            'id' => $s->id,
            'academicSessionId' => $s->academic_session_id,
            'name' => $s->name,
            'startDate' => optional($s->start_date)?->toDateString(),
            'endDate' => optional($s->end_date)?->toDateString(),
            'isActive' => $s->is_active,
            'registrationStart' => optional($s->registration_start)?->toDateString(),
            'registrationEnd' => optional($s->registration_end)?->toDateString(),
            // B24.4 — a lock had no visible signal anywhere.
            'lockedAt' => optional($s->locked_at)?->toISOString(),
            'lockedBy' => $s->locked_by,
            'createdAt' => optional($s->created_at)?->toISOString(),
            'updatedAt' => optional($s->updated_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
