<?php

namespace App\Modules\Result\Controllers;

use App\Models\Result\Grade;
use App\Modules\Result\Requests\SingleAdjustmentRequest;
use App\Modules\Result\Services\PublishService;
use App\Modules\Result\Services\ResultScope;
use App\Modules\Result\Services\ResultSheetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Contract C7 publish preview + SUPER_ADMIN amend-published. (The publish POST itself stays on GradeController::publish.) */
class ResultPublishController extends ResultBaseController
{
    public function __construct(private readonly PublishService $publisher, private readonly ResultScope $scope, private readonly ResultSheetService $sheets)
    {
    }

    public function preview(Request $request): JsonResponse
    {
        $user = $this->needWrite($request, 'results.publish');
        $request->validate([
            // B25/brief item 9 — academicSessionId resolves to that session's
            // one auto-managed semester for a SESSION-structured major program.
            'semesterId' => [\Illuminate\Validation\Rule::requiredIf(fn () => ! $request->filled('academicSessionId')), 'nullable', 'integer', 'exists:semesters,id'],
            'academicSessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'majorProgramId' => ['nullable', 'integer'],
        ]);

        $semesterId = $request->filled('semesterId') ? $request->integer('semesterId') : $this->resolveSessionSemesterId($request->integer('academicSessionId'));

        return response()->json(['data' => $this->publisher->preview($user, $semesterId, $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null)]);
    }

    public function amend(SingleAdjustmentRequest $request, int $gradeId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.amend_published');
        abort_unless($user->isSuperAdmin(), Response::HTTP_FORBIDDEN, 'Only a super admin can amend a published grade.');
        $grade = Grade::query()->find($gradeId);
        abort_if($grade === null, Response::HTTP_NOT_FOUND, 'Grade not found.');
        $offering = $this->scope->offeringForGrade($user, $grade);

        $p = $request->validated();
        $this->publisher->amend($grade, $user, $p['component'], $p['mode'], (float) $p['value'], $p['reason']);

        return response()->json(['data' => collect($this->sheets->sheet($offering, $user, false)['rows'])->firstWhere('gradeId', $grade->id)]);
    }
}
