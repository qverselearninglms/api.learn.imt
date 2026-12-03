<?php

namespace App\Modules\Course\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Course\Course;
use App\Models\Course\CoursePrerequisite;
use App\Models\Course\ProgramCourse;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Course\Requests\AddPrerequisiteRequest;
use App\Modules\Course\Requests\AssignProgramCourseRequest;
use App\Modules\Course\Requests\CreateCourseRequest;
use App\Modules\Course\Requests\UpdateCourseRequest;
use App\Modules\Course\Services\CourseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CourseController extends Controller
{
    public function __construct(
        private readonly CourseService $courses,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = Course::query();
        if ($request->filled('courseType')) {
            $query->where('course_type', $request->string('courseType'));
        }
        if ($request->filled('levelId')) {
            $query->where('level_id', $request->integer('levelId'));
        }
        if ($request->filled('departmentId')) {
            $query->where('owning_department_id', $request->integer('departmentId'));
        }

        return response()->json(['data' => $query->orderBy('code')->get()->map(fn(Course $c) => $this->serialize($c))->values()->all()]);
    }

    public function show(Request $request, Course $course): JsonResponse
    {
        $this->authenticatedUser($request);
        $course->load('prerequisites.prerequisite');

        return response()->json(['data' => [
            ...$this->serialize($course),
            'prerequisites' => $course->prerequisites->map(fn($p) => ['id' => $p->prerequisite->id, 'code' => $p->prerequisite->code, 'title' => $p->prerequisite->title])->values()->all(),
        ]]);
    }

    public function store(CreateCourseRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $course = Course::query()->create([
            'code' => strtoupper($payload['code']),
            'title' => $payload['title'],
            'description' => $payload['description'] ?? null,
            'credit_units' => $payload['creditUnits'],
            'course_type' => $payload['courseType'],
            'level_id' => $payload['levelId'] ?? null,
            'owning_department_id' => $payload['owningDepartmentId'] ?? null,
            'curriculum_semester' => $payload['curriculumSemester'] ?? null,
            'syllabus' => $payload['syllabus'] ?? null,
            'is_active' => true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Course', 'entityId' => $course->id, 'newValues' => $course->only(['code', 'title', 'description', 'credit_units', 'course_type', 'level_id', 'owning_department_id', 'syllabus', 'is_active'])]);
        Log::info('Course created', ['courseId' => $course->id, 'code' => $course->code, 'adminId' => $admin->id]);
        // Curriculum offerings (2026-11-25): offered in every session that hasn't ended.
        app(\App\Modules\Course\Services\CurriculumOfferingService::class)->generateForCourse($course);

        return response()->json(['data' => $this->serialize($course)], Response::HTTP_CREATED);
    }

    public function update(UpdateCourseRequest $request, Course $course): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $course->only(['code', 'title', 'description', 'credit_units', 'course_type', 'level_id', 'owning_department_id', 'curriculum_semester', 'syllabus']);

        $updates = array_filter([
            'code' => isset($payload['code']) ? strtoupper($payload['code']) : null,
            'title' => $payload['title'] ?? null,
            'description' => array_key_exists('description', $payload) ? $payload['description'] : null,
            'credit_units' => $payload['creditUnits'] ?? null,
            'course_type' => $payload['courseType'] ?? null,
            'owning_department_id' => array_key_exists('owningDepartmentId', $payload) ? $payload['owningDepartmentId'] : null,
            'syllabus' => array_key_exists('syllabus', $payload) ? $payload['syllabus'] : null,
        ], static fn ($v) => $v !== null);

        // Handled outside the array_filter above so an explicit
        // curriculumSemester: null / levelId: null (clearing either back to
        // "unassigned" — Program Structure Depth made levelId:null a real,
        // meaningful value, not just "not provided") isn't silently dropped
        // the way the filtered fields above would drop it.
        if (array_key_exists('curriculumSemester', $payload)) {
            $updates['curriculum_semester'] = $payload['curriculumSemester'];
        }
        if (array_key_exists('levelId', $payload)) {
            $updates['level_id'] = $payload['levelId'];
        }

        $course->update($updates);
        if (array_key_exists('curriculum_semester', $updates) || array_key_exists('level_id', $updates)) {
            // Curriculum offerings (2026-11-25): newly placed in the curriculum.
            app(\App\Modules\Course\Services\CurriculumOfferingService::class)->generateForCourse($course);
        }

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Course', 'entityId' => $course->id, 'oldValues' => $old, 'newValues' => $course->fresh()->only(['code', 'title', 'description', 'credit_units', 'course_type', 'level_id', 'owning_department_id', 'curriculum_semester', 'syllabus'])]);

        return response()->json(['data' => $this->serialize($course->fresh())]);
    }

    public function destroy(Request $request, Course $course): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $course->only(['is_active']);
        $course->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Course', 'entityId' => $course->id, 'oldValues' => $old]);
        Log::info('Course deactivated', ['courseId' => $course->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    public function programCourses(Request $request, int $programId): JsonResponse
    {
        $this->authenticatedUser($request);

        $mappings = ProgramCourse::query()->with('course')->where('program_id', $programId)->get();

        return response()->json(['data' => $mappings->map(fn(ProgramCourse $pc) => [
            'id' => $pc->id,
            'courseId' => $pc->course_id,
            'code' => $pc->course->code,
            'title' => $pc->course->title,
            'creditUnits' => $pc->course->credit_units,
            'levelId' => $pc->course->level_id,
            'curriculumSemester' => $pc->course->curriculum_semester,
            'isRequired' => $pc->is_required,
        ])->values()->all()]);
    }

    public function assignProgramCourse(AssignProgramCourseRequest $request, int $programId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $mapping = $this->courses->assignToProgram($programId, $payload['courseId'], $payload['isRequired'], $admin);

        return response()->json(['data' => [
            'id' => $mapping->id,
            'programId' => $mapping->program_id,
            'courseId' => $mapping->course_id,
            'isRequired' => $mapping->is_required,
        ]], Response::HTTP_CREATED);
    }

    public function removeProgramCourse(Request $request, int $programId, int $courseId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $mapping = ProgramCourse::query()->where('program_id', $programId)->where('course_id', $courseId)->firstOrFail();
        $old = $mapping->only(['program_id', 'course_id', 'is_required']);
        $mapping->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'ProgramCourse', 'entityId' => $mapping->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    public function prerequisites(Request $request, Course $course): JsonResponse
    {
        $this->authenticatedUser($request);
        $course->load('prerequisites.prerequisite');

        return response()->json(['data' => $course->prerequisites->map(fn(CoursePrerequisite $p) => [
            'id' => $p->id,
            'prerequisiteId' => $p->prerequisite_id,
            'code' => $p->prerequisite->code,
            'title' => $p->prerequisite->title,
        ])->values()->all()]);
    }

    public function addPrerequisite(AddPrerequisiteRequest $request, Course $course): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $prerequisite = $this->courses->addPrerequisite($course->id, $request->validated('prerequisiteId'), $admin);

        return response()->json(['data' => [
            'id' => $prerequisite->id,
            'courseId' => $prerequisite->course_id,
            'prerequisiteId' => $prerequisite->prerequisite_id,
        ]], Response::HTTP_CREATED);
    }

    public function removePrerequisite(Request $request, int $courseId, int $prerequisiteId): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        $prerequisite = CoursePrerequisite::query()
            ->where('course_id', $courseId)
            ->where('prerequisite_id', $prerequisiteId)
            ->firstOrFail();
        $old = $prerequisite->only(['course_id', 'prerequisite_id']);
        $prerequisite->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'CoursePrerequisite', 'entityId' => $prerequisite->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(Course $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'title' => $c->title,
            'description' => $c->description,
            'creditUnits' => $c->credit_units,
            'courseType' => $c->course_type,
            'levelId' => $c->level_id,
            'owningDepartmentId' => $c->owning_department_id,
            'curriculumSemester' => $c->curriculum_semester,
            'syllabus' => $c->syllabus,
            'isActive' => $c->is_active,
            'createdAt' => optional($c->created_at)?->toISOString(),
            'updatedAt' => optional($c->updated_at)?->toISOString(),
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
