<?php

namespace App\Modules\Enrollment\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Enrollment\Attendance;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Enrollment\Requests\BulkAttendanceRequest;
use App\Modules\Enrollment\Requests\RecordAttendanceRequest;
use App\Modules\Enrollment\Requests\UpdateAttendanceRequest;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attendance-taking endpoints for class schedules. Recording/updating
 * attendance is tutor-only (a tutor takes attendance for their own class);
 * viewing is either admin/tutor (by schedule) or admin/the-student-themselves
 * (by student).
 */
class AttendanceController extends Controller
{
    public function __construct(
        private readonly EnrollmentService $enrollments,
        private readonly AuditService $audit,
    ) {
    }

    /** GET /attendance/schedule/{scheduleId} — a schedule's attendance records, optionally for one date. */
    public function bySchedule(Request $request, int $scheduleId): JsonResponse
    {
        $this->requireLecturerOrAdmin($request);

        $query = Attendance::query()->where('schedule_id', $scheduleId);
        if ($request->filled('attendanceDate')) {
            $query->whereDate('attendance_date', $request->string('attendanceDate'));
        }

        return response()->json(['data' => $query->get()->map(fn(Attendance $a) => $this->serialize($a))->values()->all()]);
    }

    /** GET /attendance/student/{studentId} — one student's full attendance history, newest first. */
    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        $records = Attendance::query()->where('student_id', $studentId)->orderByDesc('attendance_date')->get();

        return response()->json(['data' => $records->map(fn(Attendance $a) => $this->serialize($a))->values()->all()]);
    }

    /** POST /attendance — record one student's attendance for a schedule. */
    public function store(RecordAttendanceRequest $request): JsonResponse
    {
        $lecturer = $this->requireLecturer($request);
        $attendance = $this->enrollments->recordAttendance($request->validated(), $lecturer);

        return response()->json(['data' => $this->serialize($attendance)], Response::HTTP_CREATED);
    }

    /** POST /attendance/bulk — record a whole class's attendance for one schedule/date in one call. */
    public function bulkStore(BulkAttendanceRequest $request): JsonResponse
    {
        $lecturer = $this->requireLecturer($request);
        $payload = $request->validated();

        $result = $this->enrollments->recordBulkAttendance($payload['scheduleId'], $payload['attendanceDate'], $payload['records'], $lecturer);

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }

    /** PATCH /attendance/{attendance} — correct a previously recorded status/remarks, audit-logged. */
    public function update(UpdateAttendanceRequest $request, Attendance $attendance): JsonResponse
    {
        $lecturer = $this->requireLecturer($request);
        $payload = $request->validated();
        $old = $attendance->only(['status', 'remarks']);

        $attendance->update(array_filter([
            'status' => $payload['status'] ?? null,
            'remarks' => array_key_exists('remarks', $payload) ? $payload['remarks'] : null,
        ], static fn ($v) => $v !== null));

        $this->audit->log(['userId' => $lecturer->id, 'action' => 'UPDATE', 'entityType' => 'Attendance', 'entityId' => $attendance->id, 'oldValues' => $old, 'newValues' => $attendance->only(['status', 'remarks'])]);

        return response()->json(['data' => $this->serialize($attendance->fresh())]);
    }

    /** Shapes one attendance record for API responses. */
    private function serialize(Attendance $a): array
    {
        return [
            'id' => $a->id,
            'studentId' => $a->student_id,
            'scheduleId' => $a->schedule_id,
            'attendanceDate' => optional($a->attendance_date)?->toDateString(),
            'status' => $a->status,
            'remarks' => $a->remarks,
        ];
    }

    /** Guard clause: 401s if no authenticated user is on the request. */
    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the tutor role. */
    private function requireLecturer(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('tutor'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin or tutor role. */
    private function requireLecturerOrAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
