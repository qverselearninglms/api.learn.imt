<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Result\CgpaHistory;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Result\Services\ResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CgpaController extends Controller
{
    public function __construct(private readonly ResultService $results)
    {
    }

    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        $history = CgpaHistory::query()->with('semester.academicSession')->where('student_id', $studentId)->orderByDesc('id')->get();
        $currentCgpa = Student::query()->where('id', $studentId)->value('current_cgpa');

        return response()->json([
            'data' => $history->map(fn(CgpaHistory $h) => [
                'id' => $h->id,
                'semesterId' => $h->semester_id,
                'semester' => ['name' => $h->semester->name, 'academicSession' => ['name' => $h->semester->academicSession->name]],
                'gpa' => (float) $h->gpa,
                'cgpa' => (float) $h->cgpa,
                'totalCreditUnits' => $h->total_credit_units,
            ])->values()->all(),
            'currentCGPA' => $currentCgpa !== null ? (float) $currentCgpa : null,
        ]);
    }

    public function calculate(Request $request, int $studentId, int $semesterId): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $history = $this->results->calculateCgpa($studentId, $semesterId, $admin);

        return response()->json(['data' => [
            'id' => $history->id,
            'studentId' => $history->student_id,
            'semesterId' => $history->semester_id,
            'gpa' => (float) $history->gpa,
            'cgpa' => (float) $history->cgpa,
            'totalCreditUnits' => $history->total_credit_units,
        ]]);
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
