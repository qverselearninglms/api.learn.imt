<?php

namespace App\Modules\Course\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Academic\Department;
use App\Models\Academic\Level;
use App\Models\Academic\Semester;
use App\Models\Course\ClassSchedule;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncLecturerAssignment;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Course\Requests\AssignLecturerRequest;
use App\Modules\Course\Requests\CreateClassScheduleRequest;
use App\Modules\Course\Requests\CreateCourseOfferingRequest;
use App\Modules\Course\Requests\UpdateClassScheduleRequest;
use App\Modules\Course\Requests\UpdateCourseOfferingRequest;
use App\Modules\Course\Services\CourseService;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CourseOfferingController extends Controller
{
    use ScopesByMajorProgram;

    /**
     * missing_course_offering_enrichment.readme.md — every relation
     * serialize()/serializeCourse() reach into, loaded up front so the
     * enrichment (term names, credit units, owning department/faculty,
     * mapped programs, category breadcrumb) costs one query per relation
     * across the whole list rather than per offering. course.level's
     * academicUnits and owningDepartment('.faculty')'s academicUnit are
     * chained through to moodleSyncCategory for categoryPath's
     * moodleCategoryId — see categoryPathFor().
     */
    private const OFFERING_EAGER_LOADS = [
        'academicSession',
        'semester',
        'course.level.academicUnits.moodleSyncCategory',
        'course.owningDepartment.academicUnit.moodleSyncCategory',
        'course.owningDepartment.faculty.academicUnit.moodleSyncCategory',
        'course.programCourses.program.department.faculty',
    ];

    public function __construct(
        private readonly CourseService $courses,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        $query = CourseOffering::query()
            ->with(self::OFFERING_EAGER_LOADS)
            ->withCount(['enrollments as enrolled_count' => fn($q) => $q->where('status', 'ENROLLED')]);
        // Major-Program Scoping enforcement (added 2026-09-14) — only ever
        // narrows a caller who actually holds a scoped role grant (see
        // User::majorProgramScope()'s docblock); students/lecturers, who
        // never get one, are unaffected. A course can map to more than one
        // Program (course.programCourses is many-to-many) — in scope if
        // ANY of its mapped programs is in the caller's scope.
        $query = $this->applyMajorProgramScope($query, $user, 'course.programCourses.program', $request);

        // Bug fixed 2026-09-17, found live: a part-time student's course
        // registration screen showed all 12 offerings across every
        // program (Sociology, Biology, Chemistry, Physics, Certificate
        // programs, CIPM remedial classes...), not just their own -
        // applyMajorProgramScope() above deliberately never restricts a
        // plain student (per its own docblock, only a caller holding a
        // scoped role grant is narrowed), and the frontend calls this
        // endpoint with no filters at all. Additive on top of everything
        // above, not a replacement for it - narrows to the student's own
        // enrolled program (which already implies their department/
        // faculty/major program transitively, since course.programCourses
        // is keyed by program, not just major program), their own current
        // level (CERTIFICATE-track students with no current_level_id are
        // left unrestricted by level - there's no comparable field to
        // match), and the currently active semester. A non-student caller
        // (admin/staff/lecturer) is completely unaffected.
        $studentScope = $this->studentOwnScope($user);
        if ($studentScope !== null) {
            $query->whereHas('course.programCourses', fn($q) => $q->where('program_id', $studentScope['programId']));
            if ($studentScope['levelId'] !== null) {
                $query->whereHas('course', fn($q) => $q->where('level_id', $studentScope['levelId']));
            }
            if ($studentScope['semesterId'] !== null) {
                $query->where('semester_id', $studentScope['semesterId']);
            }
        }

        if ($request->filled('semesterId')) {
            $query->where('semester_id', $request->integer('semesterId'));
        }
        if ($request->filled('sessionId')) {
            $query->where('academic_session_id', $request->integer('sessionId'));
        }
        // ?activeSession=1 (2026-11-27): only offerings of an active session,
        // e.g. a tutor's own course list now that course lecturers are on
        // every session's offering.
        if ($request->boolean('activeSession')) {
            $query->whereHas('academicSession', fn ($q) => $q->where('is_active', true));
        }

        // ?lecturerId= — Lecturer.id, not User.id (see doc). Filters the
        // list to that lecturer's assignments and carries role/assignedAt
        // from the matching CourseOfferingLecturer pivot row alongside.
        $lecturerId = $request->filled('lecturerId') ? $request->integer('lecturerId') : null;
        if ($lecturerId !== null) {
            $query->whereHas('lecturers', fn($q) => $q->where('lecturer_id', $lecturerId))
                ->with(['lecturers' => fn($q) => $q->where('lecturer_id', $lecturerId)]);
        }

        $offerings = $query->get();

        return response()->json(['data' => $offerings->map(function (CourseOffering $o) use ($lecturerId) {
            $lecturerContext = $lecturerId !== null ? $o->lecturers->first() : null;

            return $this->serialize($o, (int) $o->enrolled_count, $lecturerContext);
        })->values()->all()]);
    }

    public function show(Request $request, CourseOffering $offering): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $offering->load([...self::OFFERING_EAGER_LOADS, 'lecturers.lecturer.user', 'schedules']);
        $this->assertAnyMajorProgramInScope($user, $offering->course->programCourses->pluck('program.major_program_id')->all());
        $this->assertStudentOwnScope($user, $offering);
        $enrolledCount = $this->enrolledCountFor($offering);

        return response()->json(['data' => [
            ...$this->serialize($offering, $enrolledCount),
            'lecturers' => $offering->lecturers->map(fn($l) => [
                'id' => $l->id,
                'lecturerId' => $l->lecturer_id,
                'name' => trim(($l->lecturer->user->first_name ?? '') . ' ' . ($l->lecturer->user->last_name ?? '')),
                'role' => $l->role,
            ])->values()->all(),
            'schedule' => $offering->schedules->map(fn(ClassSchedule $s) => $this->serializeSchedule($s))->values()->all(),
        ]]);
    }

    public function store(CreateCourseOfferingRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $offering = $this->courses->createOffering($request->validated(), $admin);
        $offering->load(self::OFFERING_EAGER_LOADS);

        return response()->json(['data' => $this->serialize($offering, 0)], Response::HTTP_CREATED);
    }

    public function update(UpdateCourseOfferingRequest $request, CourseOffering $offering): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        // Bug fixed 2026-09-16, direct product instruction: only index()/
        // show() ever enforced major-program scope on this whole
        // controller — every mutating action below (update, destroy,
        // (un)assignLecturer, the schedule CRUD) let a scoped admin act on
        // an out-of-scope offering directly by id. requireAdmin() only
        // confirms the caller holds the `admin` role somewhere — an admin
        // role grant can itself be major-program-scoped (UserRoleController's
        // majorProgramIds), which this never checked against the specific
        // target record.
        $this->assertOfferingInScope($admin, $offering);
        $payload = $request->validated();
        $old = $offering->only(['max_capacity', 'status']);

        if (array_key_exists('status', $payload) && $payload['status'] !== $offering->status) {
            $this->assertValidStatusTransition($offering->status, $payload['status']);
        }

        $offering->update(array_filter([
            'max_capacity' => array_key_exists('maxCapacity', $payload) ? $payload['maxCapacity'] : null,
            'status' => $payload['status'] ?? null,
        ], static fn ($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'CourseOffering', 'entityId' => $offering->id, 'oldValues' => $old, 'newValues' => $offering->fresh()->only(['max_capacity', 'status'])]);
        Log::info('Course offering updated', ['offeringId' => $offering->id, 'status' => $offering->fresh()->status]);

        $fresh = $offering->fresh()->load(self::OFFERING_EAGER_LOADS);

        return response()->json(['data' => $this->serialize($fresh, $this->enrolledCountFor($fresh))]);
    }

    public function destroy(Request $request, CourseOffering $offering): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assertOfferingInScope($admin, $offering);
        $old = $offering->only(['status']);
        $offering->update(['status' => 'CANCELLED']);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'CourseOffering', 'entityId' => $offering->id, 'oldValues' => $old, 'newValues' => ['status' => 'CANCELLED']]);
        Log::info('Course offering cancelled', ['offeringId' => $offering->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    public function assignLecturer(AssignLecturerRequest $request, CourseOffering $offering): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assertOfferingInScope($admin, $offering);
        $payload = $request->validated();

        $assignment = $this->courses->assignLecturer($offering, $payload['lecturerId'], $payload['role'] ?? 'primary', $admin);

        return response()->json(['data' => [
            'id' => $assignment->id,
            'offeringId' => $assignment->offering_id,
            'lecturerId' => $assignment->lecturer_id,
            'role' => $assignment->role,
        ]], Response::HTTP_CREATED);
    }

    public function removeLecturer(Request $request, CourseOffering $offering, int $lecturerId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assertOfferingInScope($admin, $offering);

        $assignment = CourseOfferingLecturer::query()
            ->where('offering_id', $offering->id)
            ->where('lecturer_id', $lecturerId)
            ->firstOrFail();
        $old = $assignment->only(['offering_id', 'lecturer_id', 'role']);

        // Direct request, 2026-09-23 (sandbox/tutor-moodle-sync/
        // API_CONTRACTS.md §2, "Auto-unenrol on removal") — captured
        // BEFORE $assignment->delete() below, since
        // moodle_sync_lecturer_assignments.offering_lecturer_id has
        // cascadeOnDelete() — the mapping row (and the moodle_user_id/
        // moodle_course_id it points at) would otherwise vanish the
        // instant the assignment itself is deleted.
        $moodleMapping = MoodleSyncLecturerAssignment::query()
            ->where('offering_lecturer_id', $assignment->id)
            ->where('sync_status', 'SYNCED')
            ->with(['syncUser', 'syncCourse'])
            ->first();

        $assignment->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'CourseOfferingLecturer', 'entityId' => $assignment->id, 'oldValues' => $old]);

        if ($moodleMapping !== null && $moodleMapping->syncUser?->moodle_user_id !== null && $moodleMapping->syncCourse?->moodle_course_id !== null) {
            $moodleUserId = $moodleMapping->syncUser->moodle_user_id;
            $moodleCourseId = $moodleMapping->syncCourse->moodle_course_id;
            $adminId = $admin->id;

            // Deferred the same way the push side is — see
            // UserModuleService::createLecturer()'s matching comment,
            // including why this is `static function` (avoids
            // implicitly binding $this — this controller instance — into
            // the deferred job).
            dispatch(static function () use ($moodleUserId, $moodleCourseId, $adminId) {
                try {
                    $syncAdmin = User::query()->find($adminId);
                    if ($syncAdmin === null) {
                        return;
                    }
                    app(MoodleSyncService::class)->unenrolLecturerFromCourse($moodleUserId, $moodleCourseId, $syncAdmin);
                } catch (Throwable $e) {
                    Log::warning('Moodle lecturer unenrol failed', ['moodleUserId' => $moodleUserId, 'moodleCourseId' => $moodleCourseId, 'error' => $e->getMessage()]);
                }
            })->afterResponse();
        }

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    public function listSchedules(Request $request, CourseOffering $offering): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $this->assertOfferingInScope($user, $offering);
        $schedules = ClassSchedule::query()->where('offering_id', $offering->id)->get();

        return response()->json(['data' => $schedules->map(fn(ClassSchedule $s) => $this->serializeSchedule($s))->values()->all()]);
    }

    public function createSchedule(CreateClassScheduleRequest $request, CourseOffering $offering): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assertOfferingInScope($admin, $offering);
        $schedule = $this->courses->createSchedule($offering, $request->validated(), $admin);

        return response()->json(['data' => $this->serializeSchedule($schedule)], Response::HTTP_CREATED);
    }

    public function updateSchedule(UpdateClassScheduleRequest $request, ClassSchedule $schedule): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assertOfferingInScope($admin, $schedule->offering()->with('course.programCourses.program')->first());
        $updated = $this->courses->updateSchedule($schedule, $request->validated(), $admin);

        return response()->json(['data' => $this->serializeSchedule($updated)]);
    }

    public function destroySchedule(Request $request, ClassSchedule $schedule): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->assertOfferingInScope($admin, $schedule->offering()->with('course.programCourses.program')->first());
        $old = $schedule->only(['offering_id', 'lecturer_id', 'day_of_week', 'start_time', 'end_time', 'venue', 'class_type']);
        $schedule->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'ClassSchedule', 'entityId' => $schedule->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function enrolledCountFor(CourseOffering $o): int
    {
        return StudentEnrollment::query()->where('offering_id', $o->id)->where('status', 'ENROLLED')->count();
    }

    private function serialize(CourseOffering $o, int $enrolledCount, ?CourseOfferingLecturer $lecturerContext = null): array
    {
        $course = $o->relationLoaded('course') ? $o->course : null;

        $data = [
            'id' => $o->id,
            'courseId' => $o->course_id,
            'academicSessionId' => $o->academic_session_id,
            // A28: the offering's session's major program; majorProgramIds = every major program its course serves (an offering can span several).
            'majorProgramId' => $o->relationLoaded('academicSession') ? $o->academicSession?->major_program_id : null,
            'majorProgramIds' => $course !== null && $course->relationLoaded('programCourses')
                ? $course->programCourses->map(fn($pc) => $pc->program?->major_program_id)->filter()->unique()->values()->all()
                : [],
            'semesterId' => $o->semester_id,
            'maxCapacity' => $o->max_capacity,
            'enrolledCount' => $enrolledCount,
            'status' => $o->status,
            'createdAt' => optional($o->created_at)?->toISOString(),
            'updatedAt' => optional($o->updated_at)?->toISOString(),
            'session' => $o->relationLoaded('academicSession') && $o->academicSession !== null
                ? ['id' => $o->academicSession->id, 'name' => $o->academicSession->name]
                : null,
            'semester' => $o->relationLoaded('semester') && $o->semester !== null
                ? ['id' => $o->semester->id, 'name' => $o->semester->name]
                : null,
            'course' => $course !== null ? $this->serializeCourse($course) : null,
        ];

        if ($lecturerContext !== null) {
            $data['role'] = $lecturerContext->role;
            $data['assignedAt'] = optional($lecturerContext->created_at)?->toISOString();
        }

        return $data;
    }

    private function serializeCourse(Course $course): array
    {
        $department = $course->relationLoaded('owningDepartment') ? $course->owningDepartment : null;
        $level = $course->relationLoaded('level') ? $course->level : null;

        return [
            'id' => $course->id,
            'code' => $course->code,
            'title' => $course->title,
            'creditUnits' => $course->credit_units,
            'courseType' => $course->course_type,
            'level' => $level !== null ? [
                'id' => $level->id,
                'name' => $level->name,
                'numericValue' => $level->numeric_value,
            ] : null,
            'owningDepartment' => $department !== null ? [
                'id' => $department->id,
                'name' => $department->name,
                'code' => $department->code,
                'faculty' => $department->faculty !== null ? [
                    'id' => $department->faculty->id,
                    'name' => $department->faculty->name,
                    'code' => $department->faculty->code,
                ] : null,
            ] : null,
            'programs' => $this->serializeProgramsFor($course),
            'categoryPath' => $this->categoryPathFor($department, $level),
        ];
    }

    private function serializeProgramsFor(Course $course): array
    {
        if (!$course->relationLoaded('programCourses')) {
            return [];
        }

        return $course->programCourses
            ->filter(fn($pc) => $pc->program !== null && $pc->program->department !== null && $pc->program->department->faculty !== null)
            ->map(function ($pc) {
                $program = $pc->program;
                $department = $program->department;
                $faculty = $department->faculty;

                return [
                    'id' => $program->id,
                    'name' => $program->name,
                    'code' => $program->code,
                    'degreeType' => $program->degree_type,
                    'isRequired' => (bool) $pc->is_required,
                    'department' => ['id' => $department->id, 'name' => $department->name, 'code' => $department->code],
                    'faculty' => ['id' => $faculty->id, 'name' => $faculty->name, 'code' => $faculty->code],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * missing_course_offering_enrichment.readme.md's categoryPath, adapted
     * to this app's actual schema — the doc's MoodleSyncCategory.entityType/
     * entityId columns were dropped by the Multi-Structure Portal restructure
     * (2026_08_25_000009) in favor of AcademicUnit mirror nodes. Faculty and
     * Department each mirror to exactly one AcademicUnit (unique FK); Level
     * mirrors unparented and is looked up the same way even though its FK
     * isn't unique in the schema, because AcademicUnitMirrorService only
     * ever firstOrCreate()s one row per level.
     */
    private function categoryPathFor(?Department $department, ?Level $level): array
    {
        $path = [];

        if ($department !== null) {
            $faculty = $department->faculty;
            if ($faculty !== null) {
                $path[] = [
                    'entityType' => 'faculty',
                    'entityId' => $faculty->id,
                    'name' => $faculty->name,
                    'moodleCategoryId' => $faculty->academicUnit?->moodleSyncCategory?->moodle_category_id,
                ];
            }

            $path[] = [
                'entityType' => 'department',
                'entityId' => $department->id,
                'name' => $department->name,
                'moodleCategoryId' => $department->academicUnit?->moodleSyncCategory?->moodle_category_id,
            ];
        }

        if ($level !== null) {
            $levelUnit = $level->relationLoaded('academicUnits') ? $level->academicUnits->first() : null;

            $path[] = [
                'entityType' => 'level',
                'entityId' => $level->id,
                'name' => $level->name,
                'moodleCategoryId' => $levelUnit?->moodleSyncCategory?->moodle_category_id,
            ];
        }

        return $path;
    }

    private function serializeSchedule(ClassSchedule $s): array
    {
        return [
            'id' => $s->id,
            'offeringId' => $s->offering_id,
            'lecturerId' => $s->lecturer_id,
            'dayOfWeek' => $s->day_of_week,
            'startTime' => $s->start_time,
            'endTime' => $s->end_time,
            'venue' => $s->venue,
            'classType' => $s->class_type,
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /**
     * Added 2026-09-17 alongside index()'s own fix — null for anyone who
     * isn't a plain student (admin/staff/lecturer aren't restricted by
     * this, only by applyMajorProgramScope() above, which already treats
     * them differently). programId always resolves (students.program_id
     * is required); levelId is null for a CERTIFICATE-track student
     * (students.current_level_id is nullable — see
     * 2026_09_14_000005_program_structure_depth.php), meaning "don't
     * restrict by level" rather than "restrict to no level"; semesterId is
     * null only if nothing is currently marked active, same reasoning.
     *
     * @return array{programId: int, levelId: ?int, semesterId: ?int}|null
     */
    private function studentOwnScope(User $user): ?array
    {
        $student = $user->student;
        if ($student === null) {
            return null;
        }

        // The student's own major program's term (2026-10-29), not the first active one.
        $activeSemester = app(\App\Modules\Academic\Services\ActiveTermResolver::class)->semesterForUser($user);

        return [
            'programId' => $student->program_id,
            'levelId' => $student->current_level_id,
            'semesterId' => $activeSemester?->id,
        ];
    }

    /** show()'s equivalent of index()'s studentOwnScope() filter — 403s instead of silently filtering, since a specific id was asked for directly. */
    private function assertStudentOwnScope(User $user, CourseOffering $offering): void
    {
        $scope = $this->studentOwnScope($user);
        if ($scope === null) {
            return;
        }

        $offering->loadMissing('course.programCourses');
        $inProgram = $offering->course->programCourses->pluck('program_id')->contains($scope['programId']);
        $inLevel = $scope['levelId'] === null || $offering->course->level_id === $scope['levelId'];
        $inSemester = $scope['semesterId'] === null || $offering->semester_id === $scope['semesterId'];

        abort_unless($inProgram && $inLevel && $inSemester, Response::HTTP_FORBIDDEN, 'This course offering is not part of your current program, level, or semester.');
    }

    /**
     * Shared by every action below that operates on one specific offering
     * (or, via a schedule, the offering it belongs to) — same
     * "in scope if ANY of its mapped programs is" rule show()/index()
     * already use, just reused for the write-side actions that were
     * missing it (2026-09-16 fix, see update()'s own comment).
     */
    private function assertOfferingInScope(User $user, ?CourseOffering $offering): void
    {
        abort_if($offering === null, Response::HTTP_NOT_FOUND, 'Course offering not found.');
        $offering->loadMissing('course.programCourses.program');
        $this->assertAnyMajorProgramInScope($user, $offering->course->programCourses->pluck('program.major_program_id')->all());
    }

    private function assertValidStatusTransition(string $from, string $to): void
    {
        $allowedTransitions = [
            'PLANNED' => ['OPEN'],
            'OPEN' => ['CLOSED', 'CANCELLED'],
        ];

        abort_unless(
            in_array($to, $allowedTransitions[$from] ?? [], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "Cannot transition offering status from {$from} to {$to}."
        );
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
