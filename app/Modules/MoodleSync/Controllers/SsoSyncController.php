<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\MoodleSync\Services\MoodleSsoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** MISSING_BACKEND_APIS.md §2.15 POST /moodle-sync/sso/launch — Student. */
class SsoSyncController extends Controller
{
    public function __construct(private readonly MoodleSsoService $sso)
    {
    }

    public function launch(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        $student = Student::query()->where('user_id', $user->id)->first();
        abort_if($student === null, Response::HTTP_FORBIDDEN, 'This endpoint is for students only.');

        $moodleCourseId = (int) $request->validate(['moodleCourseId' => ['required', 'integer']])['moodleCourseId'];

        // Before going to Moodle, make sure it has all of this student's
        // courses (at most every 10 minutes per student).
        if (\Illuminate\Support\Facades\Cache::add("moodle-self-heal:{$student->id}", 1, now()->addMinutes(10))) {
            app(\App\Modules\MoodleSync\Services\MoodleSyncService::class)->ensureStudentInMoodle($student);
        }
        $launchUrl = $this->sso->buildCourseLaunchUrlForMoodleCourse($student, $moodleCourseId);

        return response()->json(['launchUrl' => $launchUrl]);
    }

    /**
     * POST /moodle-sync/sso/admin-launch (2026-11-27), admin and super
     * admin: the floating "Open LMS" button. Returns { data: { redirectUrl } }.
     */
    public function adminLaunch(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        $roleWarnings = [];
        $url = $this->sso->buildStaffLaunchUrl($user, $roleWarnings);

        return response()->json(['data' => ['redirectUrl' => $url, 'roleWarnings' => $roleWarnings]]);
    }
}
