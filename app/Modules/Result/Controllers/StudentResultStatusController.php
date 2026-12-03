<?php

namespace App\Modules\Result\Controllers;

use App\Models\Course\CourseOffering;
use App\Models\Result\Grade;
use App\Models\Result\ResultPolicy;
use App\Modules\Result\Services\FeeGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** GET /results/students/me/result-status?semesterId= (contract C7 "Student"). */
class StudentResultStatusController extends ResultBaseController
{
    public function __construct(private readonly FeeGate $feeGate)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        abort_unless($user->hasAnyPermission(['results.view.own', 'my-results.view']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');
        $request->validate(['semesterId' => ['required', 'integer', 'exists:semesters,id']]);
        $semesterId = $request->integer('semesterId');

        $student = $user->student()->first();
        abort_if($student === null, Response::HTTP_NOT_FOUND, 'Student profile not found.');

        $grades = Grade::query()->where('student_id', $student->id)->where('semester_id', $semesterId)->get(['course_id', 'status']);
        $published = $grades->contains('status', 'PUBLISHED');

        $withheld = false;
        if ($grades->contains('status', 'APPROVED')) {
            $offering = CourseOffering::query()->with('academicSession')->where('semester_id', $semesterId)->whereIn('course_id', $grades->where('status', 'APPROVED')->pluck('course_id'))->first();
            $withheld = $offering !== null
                && ResultPolicy::forMajorProgram($offering->academicSession?->major_program_id)->fee_gate_enabled
                && isset($this->feeGate->indebtedStudents($offering->academic_session_id, [$student->id])[$student->id]);
        }

        return response()->json(['data' => ['semesterId' => $semesterId, 'published' => $published, 'withheld' => $withheld, 'reason' => $withheld ? 'OUTSTANDING_FEES' : null]]);
    }
}
