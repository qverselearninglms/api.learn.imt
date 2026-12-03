<?php

namespace App\Modules\Course\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Course\Course;
use App\Models\Course\CourseLecturer;
use App\Models\User;
use App\Modules\Course\Requests\AssignCourseLecturerRequest;
use App\Modules\Course\Requests\UpdateCourseLecturerRequest;
use App\Modules\Course\Services\CourseLecturerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Course lecturers (2026-11-27), admin and super admin: lecturers are
 * assigned to courses, not to one session's offering (CourseLecturerService).
 */
class CourseLecturerController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly CourseLecturerService $service) {}

    /** GET /courses/lecturer-assignments?lecturerId= */
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $lecturerId = (int) $request->validate(['lecturerId' => ['required', 'integer']])['lecturerId'];

        return response()->json(['data' => $this->service->forLecturer($lecturerId)->map(fn (CourseLecturer $a) => $this->serialize($a))->values()->all()]);
    }

    /** GET /courses/lecturer-assignments/courses?majorProgramId=&programId= — the courses to assign, with their lecturers. */
    public function courses(Request $request): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $programId = $request->filled('programId') ? $request->integer('programId') : null;

        $query = Course::query()->where('is_active', true)
            ->with(['level', 'courseGroup', 'programCourses.program', 'lecturerAssignments.lecturer.user']);
        $query = $this->applyMajorProgramScope($query, $user, 'programCourses.program', $request);
        if ($programId !== null) {
            $query->whereHas('programCourses', fn ($q) => $q->where('program_id', $programId));
        }

        return response()->json(['data' => $query->orderBy('code')->get()->map(fn (Course $c) => [
            ...$this->serializeCourse($c),
            'lecturers' => $c->lecturerAssignments->map(fn (CourseLecturer $a) => [
                'id' => $a->id,
                'lecturerId' => $a->lecturer_id,
                'name' => trim(($a->lecturer?->user?->first_name ?? '').' '.($a->lecturer?->user?->last_name ?? '')),
                'role' => $a->role,
            ])->values()->all(),
        ])->values()->all()]);
    }

    /** POST /courses/lecturer-assignments { courseId, lecturerId, role } */
    public function store(AssignCourseLecturerRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $data = $request->validated();
        $course = Course::query()->with('programCourses.program')->findOrFail($data['courseId']);
        $this->assertAnyMajorProgramInScope($admin, $course->programCourses->pluck('program.major_program_id')->all());

        $assignment = $this->service->assign($course, (int) $data['lecturerId'], $data['role'] ?? 'primary', $admin);

        return response()->json(['data' => $this->serialize($assignment->load(['course.level', 'course.programCourses.program']))], Response::HTTP_CREATED);
    }

    /** PATCH /courses/lecturer-assignments/{id} { role } */
    public function update(UpdateCourseLecturerRequest $request, int $id): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $assignment = $this->findInScope($admin, $id);

        $assignment = $this->service->changeRole($assignment, $request->validated()['role'], $admin);

        return response()->json(['data' => $this->serialize($assignment)]);
    }

    /** DELETE /courses/lecturer-assignments/{id} — also off the course's offerings in sessions that haven't ended. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->service->remove($this->findInScope($admin, $id), $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function findInScope(User $admin, int $id): CourseLecturer
    {
        $assignment = CourseLecturer::query()->with(['course.level', 'course.programCourses.program'])->findOrFail($id);
        $this->assertAnyMajorProgramInScope($admin, $assignment->course->programCourses->pluck('program.major_program_id')->all());

        return $assignment;
    }

    private function serialize(CourseLecturer $a): array
    {
        return [
            'id' => $a->id,
            'courseId' => $a->course_id,
            'lecturerId' => $a->lecturer_id,
            'role' => $a->role,
            'assignedAt' => optional($a->created_at)?->toISOString(),
            'course' => $a->course ? $this->serializeCourse($a->course) : null,
        ];
    }

    private function serializeCourse(Course $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'title' => $c->title,
            'creditUnits' => $c->credit_units,
            'courseType' => $c->course_type,
            'levelId' => $c->level_id,
            'levelName' => $c->level?->name,
            'curriculumSemester' => $c->curriculum_semester !== null ? (int) $c->curriculum_semester : null,
            'courseGroup' => $c->course_group_id !== null ? ['id' => $c->course_group_id, 'name' => $c->courseGroup?->name, 'code' => $c->courseGroup?->code] : null,
            'programs' => $c->programCourses->map(fn ($pc) => [
                'id' => $pc->program_id,
                'name' => $pc->program?->name,
                'code' => $pc->program?->code,
                'majorProgramId' => $pc->program?->major_program_id,
            ])->values()->all(),
            'majorProgramIds' => $c->programCourses->pluck('program.major_program_id')->filter()->unique()->values()->all(),
        ];
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
