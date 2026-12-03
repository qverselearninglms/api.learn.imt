<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Result\Services\StudentResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Multi-Structure Portal restructure, api-v2.md §"Student Results & Courses" — Student only. */
class StudentResultController extends Controller
{
    public function __construct(private readonly StudentResultService $service)
    {
    }

    public function myResults(Request $request): JsonResponse
    {
        $student = $this->requireStudent($request);

        return response()->json($this->service->getResults($student));
    }

    public function download(Request $request, int $semesterId)
    {
        $student = $this->requireStudent($request);

        return $this->service->downloadSemesterResult($student, $semesterId);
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
