<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\MoodleSync\Services\MoodleSsoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Multi-Structure Portal restructure, README.md §9.5, api-v2.md
 * §"Student Results & Courses" — a student's own enrolled-courses list
 * and the Moodle SSO course launch. Course CONTENT lives entirely on
 * Moodle per product direction (MISSING_BACKEND_APIS.md §2.15) — this
 * only shows which courses a student is enrolled in and hands off to
 * Moodle via SSO, never renders course materials itself.
 */
class StudentCourseController extends Controller
{
    public function __construct(private readonly MoodleSsoService $sso)
    {
    }

    /** GET /students/me/courses */
    public function myCourses(Request $request): JsonResponse
    {
        $student = $this->requireStudent($request);

        $enrollments = StudentEnrollment::query()
            ->with(['offering.course', 'offering.semester', 'offering.moodleSyncCourse'])
            ->where('student_id', $student->id)
            ->where('status', 'ENROLLED')
            ->get();

        return response()->json(['data' => $enrollments->map(fn (StudentEnrollment $e) => [
            'offeringId' => $e->offering_id,
            'course' => ['code' => $e->offering->course->code, 'title' => $e->offering->course->title],
            'semester' => $e->offering->semester->name,
            'moodleSynced' => $e->offering->moodleSyncCourse?->moodle_course_id !== null,
        ])->values()->all()]);
    }

    /** GET /students/me/courses/{offeringId}/launch */
    public function launch(Request $request, int $offeringId): JsonResponse
    {
        $student = $this->requireStudent($request);
        $redirectUrl = $this->sso->buildCourseLaunchUrl($student, $offeringId);

        return response()->json(['redirectUrl' => $redirectUrl]);
    }

    private function requireStudent(Request $request): Student
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        $student = Student::query()->where('user_id', $user->id)->first();
        abort_if($student === null, Response::HTTP_FORBIDDEN, 'This endpoint is for students only.');

        return $student;
    }
}
