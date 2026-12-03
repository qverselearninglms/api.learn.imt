<?php

namespace App\Modules\Enrollment\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use App\Modules\Enrollment\Requests\BulkEnrollRequest;
use App\Modules\Enrollment\Requests\CreateEnrollmentRequest;
use App\Modules\Enrollment\Requests\DropEnrollmentRequest;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Course-offering enrollment endpoints — enrolling/dropping students,
 * plus staff/admin views of who's enrolled where. Students may only act on
 * or view their own enrollments; staff/admin see everything.
 */
class EnrollmentController extends Controller
{
    public function __construct(private readonly EnrollmentService $enrollments)
    {
    }

    /** GET /enrollments — paginated, staff/admin-only, filterable by semester/student/offering. */
    public function index(Request $request): JsonResponse
    {
        $this->requireStaff($request);

        // 2026-11-25: each row carries its student and lecturers, so the list
        // no longer depends on the frontend fetching every student to name them.
        $query = StudentEnrollment::query()->with(['offering.course', 'offering.lecturers.lecturer.user', 'student.user']);
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        // Matric number, student name or email, or course code or title.
        if (($search = trim($request->string('search')->toString())) !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('student', fn ($s) => $s->search($search))
                    ->orWhereHas('offering.course', fn ($c) => $c->where('code', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%"));
            });
        }
        if ($request->filled('semesterId')) {
            $query->where('semester_id', $request->integer('semesterId'));
        }
        if ($request->filled('studentId')) {
            $query->where('student_id', $request->integer('studentId'));
        }
        if ($request->filled('offeringId')) {
            $query->where('offering_id', $request->integer('offeringId'));
        }
        // A14 — anchored on the STUDENT's own program, not the offering's
        // (an offering can itself serve more than one program).
        if ($request->filled('majorProgramId')) {
            $majorProgramId = $request->integer('majorProgramId');
            $query->whereHas('student.program', fn ($q) => $q->where('major_program_id', $majorProgramId));
        }

        $perPage = min(max((int) $request->integer('limit', 15), 1), 100);
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(StudentEnrollment $e) => $this->serialize($e))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    /** GET /enrollments/{enrollment} — staff/admin, or the enrolled student themselves. */
    public function show(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $this->requireStaffOrSelf($request, $enrollment);
        $enrollment->load('offering.course');

        return response()->json(['data' => $this->serialize($enrollment)]);
    }

    /** GET /enrollments/student/{studentId} — one student's enrollments with course + teaching-staff detail. */
    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $this->requireStaffOrSelfStudent($request, $studentId);

        $query = StudentEnrollment::query()->with(['offering.course', 'offering.lecturers.lecturer.user'])->where('student_id', $studentId);
        if ($request->filled('semesterId')) {
            $query->where('semester_id', $request->integer('semesterId'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json(['data' => $query->get()->map(fn(StudentEnrollment $e) => [
            'id' => $e->id,
            'offeringId' => $e->offering_id,
            'semesterId' => $e->semester_id,
            'status' => $e->status,
            'enrolledAt' => optional($e->enrolled_at)?->toISOString(),
            'droppedAt' => optional($e->dropped_at)?->toISOString(),
            'offering' => [
                'course' => ['code' => $e->offering->course->code, 'title' => $e->offering->course->title, 'creditUnits' => $e->offering->course->credit_units],
                'lecturers' => $e->offering->lecturers->map(fn($l) => [
                    'lecturer' => ['staffNumber' => $l->lecturer->staff_number, 'user' => ['firstName' => $l->lecturer->user->first_name, 'lastName' => $l->lecturer->user->last_name]],
                ])->values()->all(),
            ],
        ])->values()->all()]);
    }

    /**
     * GET /enrollments/trend?months= — monthly new-enrollment count + a
     * point-in-time "how many were active as of that month's end" snapshot.
     * Backs the Director Overview enrollment chart. Same
     * group-by-bucket-then-zero-fill pattern as
     * AuditLogController::stats()'s dailyActivity.
     */
    public function trend(Request $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'enrollment.view.all');

        $months = min(max((int) $request->integer('months', 6), 1), 24);

        $rows = StudentEnrollment::query()
            ->selectRaw("DATE_FORMAT(enrolled_at, '%Y-%m') as month")
            ->selectRaw('COUNT(*) as new_enrollments')
            ->where('enrolled_at', '>=', now()->subMonths($months - 1)->startOfMonth())
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $trend = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $cursor = now()->subMonths($i);
            $month = $cursor->format('Y-m');
            $monthEnd = $cursor->copy()->endOfMonth();

            $totalActive = StudentEnrollment::query()
                ->where('enrolled_at', '<=', $monthEnd)
                ->where(function ($q) use ($monthEnd) {
                    $q->whereNull('dropped_at')->orWhere('dropped_at', '>', $monthEnd);
                })
                ->count();

            $trend[] = [
                'month' => $month,
                'newEnrollments' => (int) ($rows->get($month)->new_enrollments ?? 0),
                'totalActive' => $totalActive,
            ];
        }

        return response()->json(['data' => $trend]);
    }

    /** GET /enrollments/offering/{offeringId} — roster of students enrolled in one course offering. */
    public function byOffering(Request $request, int $offeringId): JsonResponse
    {
        $this->requireStaffOrLecturer($request);

        $enrollments = StudentEnrollment::query()->with('student.user')->where('offering_id', $offeringId)->get();

        return response()->json(['data' => $enrollments->map(fn(StudentEnrollment $e) => [
            'id' => $e->id,
            'studentId' => $e->student_id,
            'matricNumber' => $e->student->matric_number,
            'name' => trim(($e->student->user->first_name ?? '') . ' ' . ($e->student->user->last_name ?? '')),
            'status' => $e->status,
        ])->values()->all()]);
    }

    /** POST /enrollments — enroll a student in one offering; students may only enroll themselves. */
    public function store(CreateEnrollmentRequest $request): JsonResponse
    {
        $user = $this->requireAdminOrStudent($request);
        $payload = $request->validated();

        $this->ensureSelfStudentOrAdmin($user, $payload['studentId']);

        $enrollment = $this->enrollments->enroll($payload['studentId'], $payload['offeringId'], $payload['semesterId'], $user);
        $enrollment->load('offering.course');

        return response()->json(['data' => $this->serialize($enrollment)], Response::HTTP_CREATED);
    }

    /**
     * POST /enrollments/bulk — admin-only. This is for enrolling a whole
     * cohort at once (e.g. a semester rollover after fees are collected
     * school-wide), not a single student's own registration - the
     * "Activate" flow on the frontend's course-registration screen calls
     * the single-offering store() below once per offering instead, which
     * already supports self-service.
     */
    public function bulkStore(BulkEnrollRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $result = $this->enrollments->bulkEnroll($payload['studentId'], $payload['offeringIds'], $payload['semesterId'], $admin);

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }

    /** POST /enrollments/{enrollment}/drop — withdraw from an offering; students may only drop their own. */
    public function drop(DropEnrollmentRequest $request, StudentEnrollment $enrollment): JsonResponse
    {
        $user = $this->requireAdminOrStudent($request);
        $this->ensureSelfStudentOrAdmin($user, $enrollment->student_id);

        $updated = $this->enrollments->drop($enrollment, $request->validated('reason'), $user);

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'droppedAt' => optional($updated->dropped_at)?->toISOString(),
        ]);
    }

    /** Shapes one enrollment for API responses. */
    private function serialize(StudentEnrollment $e): array
    {
        return [
            'id' => $e->id,
            'studentId' => $e->student_id,
            'offeringId' => $e->offering_id,
            'semesterId' => $e->semester_id,
            'status' => $e->status,
            'enrolledAt' => optional($e->enrolled_at)?->toISOString(),
            'droppedAt' => optional($e->dropped_at)?->toISOString(),
            'createdAt' => optional($e->created_at)?->toISOString(),
            'offering' => $e->relationLoaded('offering') && $e->offering !== null ? [
                'id' => $e->offering->id,
                'course' => ['code' => $e->offering->course->code, 'title' => $e->offering->course->title, 'creditUnits' => $e->offering->course->credit_units],
            ] + ($e->offering->relationLoaded('lecturers') ? [
                // Same shape as GET /enrollments/student/{id} (2026-11-25).
                'lecturers' => $e->offering->lecturers->filter(fn ($l) => $l->lecturer !== null)->map(fn ($l) => [
                    'lecturer' => ['staffNumber' => $l->lecturer->staff_number, 'user' => ['firstName' => $l->lecturer->user?->first_name, 'lastName' => $l->lecturer->user?->last_name]],
                ])->values()->all(),
            ] : []) : null,
            'student' => $e->relationLoaded('student') && $e->student !== null ? [
                'id' => $e->student->id,
                'matricNumber' => $e->student->matric_number,
                'user' => ['firstName' => $e->student->user?->first_name, 'lastName' => $e->student->user?->last_name],
            ] : null,
        ];
    }

    /** Guard clause: 403s unless the caller is admin or the enrollment's own student. */
    private function ensureSelfStudentOrAdmin(User $user, int $studentId): void
    {
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You may only act on your own enrollments.'
        );
    }

    /** Guard clause: 401s if no authenticated user is on the request. */
    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin or staff role. */
    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin or tutor role. */
    private function requireStaffOrLecturer(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'tutor']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin role. */
    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /**
     * Same as requireAdmin(), but also lets through anyone holding the given
     * permission — e.g. DIRECTOR on /enrollments/trend, whose own Permission
     * catalog entry already claims enrollment.view.all gates it, but which
     * requireAdmin()'s plain role check never actually consulted (see the
     * BURSARY/DIRECTOR 403 bug report, 2026-09-12).
     */
    private function requireAdminOrPermission(Request $request, string $permission): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless(
            $user->hasAnyRole('admin') || $user->hasPermission($permission),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to perform this action.'
        );

        return $user;
    }

    /** Guard clause: 403s unless the caller holds the admin or student role. */
    private function requireAdminOrStudent(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'student']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /** Guard clause: 403s unless the caller is admin/staff or the enrollment's own student. */
    private function requireStaffOrSelf(Request $request, StudentEnrollment $enrollment): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->student?->id === $enrollment->student_id,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this enrollment.'
        );

        return $user;
    }

    /** Guard clause: 403s unless the caller is admin/staff or the student being looked up. */
    private function requireStaffOrSelfStudent(Request $request, int $studentId): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        return $user;
    }
}
