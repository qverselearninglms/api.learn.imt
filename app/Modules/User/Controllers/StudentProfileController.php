<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\User\Student;
use App\Modules\User\Requests\UpdateStudentProfileRequest;
use App\Modules\User\Services\StudentProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Complete your profile (2026-11-26): the details every student must have.
 * /me routes for the student; /{student} routes for admins helping them.
 */
class StudentProfileController extends BaseUserController
{
    use ScopesByMajorProgram;

    public function __construct(private readonly StudentProfileService $profile) {}

    /** GET /users/students/me/profile-check */
    public function myCheck(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->profile->check($this->mine($request))]);
    }

    /** PUT /users/students/me/profile */
    public function updateMine(UpdateStudentProfileRequest $request): JsonResponse
    {
        $student = $this->mine($request);

        return response()->json(['data' => $this->profile->update($student, $request->validated(), true, $student->user_id)]);
    }

    /** POST /users/students/me/passport (image) */
    public function passportMine(Request $request): JsonResponse
    {
        $student = $this->mine($request);
        $this->validatePhoto($request);

        return response()->json(['data' => $this->profile->uploadPassport($student, $request->file('photo'), $this->actor($request))]);
    }

    /** GET /users/students/{student}/profile-check */
    public function check(Request $request, Student $student): JsonResponse
    {
        $this->guard($request, $student);

        return response()->json(['data' => $this->profile->check($student)]);
    }

    /** PUT /users/students/{student}/profile */
    public function update(UpdateStudentProfileRequest $request, Student $student): JsonResponse
    {
        $actor = $this->guard($request, $student);

        return response()->json(['data' => $this->profile->update($student, $request->validated(), false, $actor->id)]);
    }

    /** POST /users/students/{student}/passport (image) */
    public function passport(Request $request, Student $student): JsonResponse
    {
        $actor = $this->guard($request, $student);
        $this->validatePhoto($request);

        return response()->json(['data' => $this->profile->uploadPassport($student, $request->file('photo'), $actor)]);
    }

    private function mine(Request $request): Student
    {
        $student = Student::query()->where('user_id', $this->actor($request)->id)->first();
        abort_if($student === null, Response::HTTP_NOT_FOUND, 'You do not have a student record.');

        return $student;
    }

    private function guard(Request $request, Student $student): \App\Models\User
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);
        $student->loadMissing('program');
        $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);

        return $actor;
    }

    private function validatePhoto(Request $request): void
    {
        $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048']],
            ['photo.max' => 'The photo must be 2 MB or smaller.']);
    }
}
