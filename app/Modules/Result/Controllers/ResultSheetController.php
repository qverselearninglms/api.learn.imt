<?php

namespace App\Modules\Result\Controllers;

use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleGradeItemMapping;
use App\Models\Result\ResultSheet;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Exceptions\ResultException;
use App\Modules\Result\Requests\ApproveSheetRequest;
use App\Modules\Result\Requests\MapGradeItemRequest;
use App\Modules\Result\Requests\RejectSheetRequest;
use App\Modules\Result\Requests\ReopenSheetRequest;
use App\Modules\Result\Services\OfferingRecomputer;
use App\Modules\Result\Services\ResultScope;
use App\Modules\Result\Services\ResultSheetService;
use App\Modules\Result\Services\SheetWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Contract C7 "Offerings / result sheets": lists, sheet, item mapping, and the sheet-level workflow. */
class ResultSheetController extends ResultBaseController
{
    public function __construct(
        private readonly ResultScope $scope,
        private readonly ResultSheetService $sheets,
        private readonly SheetWorkflowService $workflow,
        private readonly OfferingRecomputer $recomputer,
        private readonly AuditService $audit,
    ) {
    }

    public function offerings(Request $request): JsonResponse
    {
        $user = $this->need($request, 'results.view');

        $query = $this->scope->offerings($user, $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null)
            ->where(fn ($q) => $q->whereHas('moodleSyncCourse')->orWhereHas('resultSheet'))
            ->when($request->filled('semesterId'), fn ($q) => $q->where('semester_id', $request->integer('semesterId')))
            // B25/brief item 9 — a SESSION-structured major program's caller
            // narrows by the session directly rather than a semester they
            // never chose.
            ->when($request->filled('academicSessionId'), fn ($q) => $q->where('academic_session_id', $request->integer('academicSessionId')))
            ->when($request->filled('departmentId'), fn ($q) => $q->whereHas('course', fn ($c) => $c->where('owning_department_id', $request->integer('departmentId'))))
            ->when($request->filled('programId'), fn ($q) => $q->whereHas('course.programCourses', fn ($c) => $c->where('program_id', $request->integer('programId'))))
            ->when($request->filled('search'), fn ($q) => $q->whereHas('course', fn ($c) => $c->where(fn ($w) => $w->where('code', 'like', '%'.$request->query('search').'%')->orWhere('title', 'like', '%'.$request->query('search').'%'))))
            ->when($request->boolean('mine'), fn ($q) => $q->whereHas('lecturers', fn ($l) => $l->where('lecturer_id', $user->lecturer()->value('id') ?? 0)))
            ->when($request->filled('status'), function ($q) use ($request) {
                $status = $request->query('status');
                $q->where(fn ($w) => $w->whereHas('resultSheet', fn ($s) => $s->where('status', $status))
                    ->when($status === 'DRAFT', fn ($x) => $x->orWhereDoesntHave('resultSheet')));
            })
            ->when($request->filled('flag'), fn ($q) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('grades')
                ->whereColumn('grades.course_id', 'course_offerings.course_id')->whereColumn('grades.semester_id', 'course_offerings.semester_id')
                ->whereRaw('JSON_CONTAINS(grades.flags, ?)', [json_encode((string) $request->query('flag'))])));

        $page = $query->orderByDesc('course_offerings.id')->paginate($this->perPage($request));

        return response()->json(['data' => $this->sheets->summaries(collect($page->items())), 'meta' => $this->meta($page)]);
    }

    public function sheet(Request $request, int $offeringId): JsonResponse
    {
        $user = $this->need($request, 'results.view');
        $offering = $this->scope->offeringOrFail($user, $offeringId);

        return response()->json(['data' => $this->sheets->sheet($offering, $user, $request->query('include') === 'items')]);
    }

    public function gradeItems(Request $request, int $offeringId): JsonResponse
    {
        $user = $this->need($request, 'results.view');
        $offering = $this->scope->offeringOrFail($user, $offeringId);

        return response()->json(['data' => $this->sheets->gradeItems($offering)]);
    }

    public function mapItem(MapGradeItemRequest $request, int $offeringId, int $moodleGradeItemId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.items.map');
        $offering = $this->scope->offeringOrFail($user, $offeringId);

        // Backend brief item 2 (2026-09-28): item mapping is a result write too.
        $offering->loadMissing('semester');
        if ($offering->semester?->isLocked()) {
            throw ResultException::make('SEMESTER_LOCKED', 'This semester is locked; result actions are frozen.', 423);
        }

        $sync = $offering->moodleSyncCourse;
        $mapping = $sync !== null ? MoodleGradeItemMapping::query()->where('moodle_sync_course_id', $sync->id)->where('moodle_grade_item_id', $moodleGradeItemId)->first() : null;
        abort_if($mapping === null, Response::HTTP_NOT_FOUND, 'Grade item not found.');

        $sheet = ResultSheet::forOffering($offering->id);
        if ($sheet->status !== 'DRAFT') {
            throw ResultException::make('SHEET_NOT_DRAFT', 'This result sheet is not in DRAFT; reopen or reject it first.');
        }

        $old = $mapping->only(['component', 'source']);
        $mapping->update(['component' => $request->validated('component'), 'source' => 'MANUAL', 'mapped_by' => $user->id]);
        $stats = $this->recomputer->run($offering->fresh());
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'MoodleGradeItemMapping', 'entityId' => $mapping->id, 'oldValues' => $old, 'newValues' => ['component' => $mapping->component, 'source' => 'MANUAL'] + ['rowsRecomputed' => $stats['updated']]]);

        return response()->json(['data' => collect($this->sheets->gradeItems($offering))->firstWhere('moodleGradeItemId', $moodleGradeItemId)]);
    }

    public function submit(Request $request, int $offeringId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.submit');

        return $this->summary($this->workflow->submit($this->scope->offeringOrFail($user, $offeringId), $user)->offering);
    }

    public function approve(ApproveSheetRequest $request, int $offeringId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.approve');

        return $this->summary($this->workflow->approve($this->scope->offeringOrFail($user, $offeringId), $user, $request->validated('remarks'))->offering);
    }

    public function reject(RejectSheetRequest $request, int $offeringId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.approve');

        return $this->summary($this->workflow->reject($this->scope->offeringOrFail($user, $offeringId), $user, $request->validated('remarks'))->offering);
    }

    public function reopen(ReopenSheetRequest $request, int $offeringId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.reopen');

        return $this->summary($this->workflow->reopen($this->scope->offeringOrFail($user, $offeringId), $user, $request->validated('reason'))->offering);
    }

    private function summary(CourseOffering $offering): JsonResponse
    {
        return response()->json(['data' => $this->sheets->summaries(collect([CourseOffering::query()->find($offering->id)]))[0]]);
    }
}
