<?php

namespace App\Modules\Progression\Controllers;

use App\Models\Progression\PromotionRun;
use App\Models\Progression\PromotionRunItem;
use App\Modules\Progression\Services\PromotionRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionRunController extends ProgressionBaseController
{
    public function __construct(private readonly PromotionRunService $runs)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->need($request, 'progression.run.create');

        // Two-phase progression (2026-11-24): the B26 missing_grades: "CARRYOVER" option was
        // removed; GRADES_MISSING always blocks. Refused explicitly rather than silently ignored.
        if ($request->has('missing_grades') && $request->input('missing_grades') !== null) {
            throw \App\Modules\Progression\Exceptions\ProgressionException::make(
                'MISSING_GRADES_NOT_ALLOWED',
                'Missing grades can no longer be carried over at promotion; every enrolled student needs an approved-or-better grade first.'
            );
        }

        $data = $request->validate([
            'major_program_id' => ['required', 'integer', 'exists:major_programs,id'],
            'source_session_id' => ['required', 'integer', 'exists:academic_sessions,id'],
            // B30 item 12 (2026-09-29) / B25 item 9 — required for every
            // SEMESTER-structured major program exactly as before; optional
            // only for a SESSION-structured one (Certificate/Foundational-
            // style), where a genuinely one-off final session has no
            // sensible "next session" to promote into at all. Omitting it
            // for a non-final session still fails safely — see
            // PromotionRunService::create()/CommitPromotionRunJob's guard.
            'target_session_id' => [
                \Illuminate\Validation\Rule::requiredIf(fn () => ! \App\Models\Academic\MajorProgram::query()->whereKey($request->input('major_program_id'))->where('term_structure', 'SESSION')->exists()),
                'nullable', 'integer', 'exists:academic_sessions,id',
            ],
        ]);
        $this->assertMajorProgramInScope($user, $data['major_program_id']);

        $run = $this->runs->create($data['major_program_id'], $data['source_session_id'], $data['target_session_id'] ?? null, $user);

        return response()->json(['data' => $this->serializeRun($run)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->need($request, 'progression.run.view');
        $query = PromotionRun::query();

        if ($request->filled('major_program_id')) {
            $majorProgramId = $request->integer('major_program_id');
            $this->assertMajorProgramInScope($user, $majorProgramId);
            $query->where('major_program_id', $majorProgramId);
        } elseif ($user->majorProgramScope() !== 'ALL') {
            $query->whereIn('major_program_id', collect($user->majorProgramScope())->pluck('id'));
        }
        if ($request->filled('status')) {
            $query->whereIn('status', explode(',', (string) $request->query('status')));
        }

        $paginator = $query->orderByDesc('id')->paginate(min(max((int) $request->integer('per_page', 20), 1), 100));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (PromotionRun $r) => $this->serializeRun($r))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    public function show(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.view');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        return response()->json(['data' => $this->serializeRun($run)]);
    }

    public function items(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.view');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        $query = $run->items()->with(['student.user', 'program', 'currentLevel', 'proposedNextLevel', 'provisionalLevel']);
        if ($request->filled('level_adjusted')) {
            $query->where('level_adjusted', $request->boolean('level_adjusted'));
        }
        if ($request->filled('outcome')) {
            $query->where('final_outcome', $request->string('outcome'));
        }
        if ($request->filled('program_id')) {
            $query->where('program_id', $request->integer('program_id'));
        }
        if ($request->filled('level_id')) {
            $query->where('current_level_id', $request->integer('level_id'));
        }
        if ($request->filled('has_exception')) {
            $has = $request->boolean('has_exception');
            $query->where(fn ($q) => $has ? $q->whereRaw("JSON_LENGTH(exception_codes) > 0") : $q->whereRaw("JSON_LENGTH(exception_codes) = 0"));
        }
        if ($request->filled('is_overridden')) {
            $request->boolean('is_overridden') ? $query->whereNotNull('overridden_by') : $query->whereNull('overridden_by');
        }
        if ($request->filled('search')) {
            $term = $request->string('search');
            $query->whereHas('student', fn ($q) => $q->where('matric_number', 'like', "%{$term}%")->orWhereHas('user', fn ($qq) => $qq->search($term)));
        }

        $paginator = $query->orderBy('id')->paginate(min(max((int) $request->integer('per_page', 50), 1), 200));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (PromotionRunItem $i) => $this->serializeItem($i))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage(), 'totalPages' => $paginator->lastPage()],
        ]);
    }

    public function overrideItem(Request $request, PromotionRun $run, int $itemId): JsonResponse
    {
        $user = $this->need($request, 'progression.run.override');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        $data = $request->validate(['final_outcome' => ['required', 'string'], 'override_reason' => ['required', 'string']]);
        $item = $this->runs->overrideOne($run, $itemId, $data['final_outcome'], $data['override_reason'], $user);

        return response()->json(['data' => $this->serializeItem($item)]);
    }

    public function bulkOverride(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.override');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        $data = $request->validate([
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
            'final_outcome' => ['required', 'string'],
            'override_reason' => ['required', 'string'],
        ]);
        $count = $this->runs->bulkOverride($run, $data['item_ids'], $data['final_outcome'], $data['override_reason'], $user);

        return response()->json(['data' => ['overridden' => $count]]);
    }

    public function refresh(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.create');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        return response()->json(['data' => $this->serializeRun($this->runs->refresh($run, $user))]);
    }

    public function commit(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.commit');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        $data = $request->validate(['confirm_target_session_name' => ['required', 'string']]);

        return response()->json(['data' => $this->serializeRun($this->runs->commit($run, $data['confirm_target_session_name'], $user))]);
    }

    public function reverse(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.reverse');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        $data = $request->validate(['reason' => ['required', 'string']]);

        return response()->json(['data' => $this->serializeRun($this->runs->reverse($run, $data['reason'], $user))]);
    }

    public function discard(Request $request, PromotionRun $run): JsonResponse
    {
        $user = $this->need($request, 'progression.run.create');
        $this->assertMajorProgramInScope($user, $run->major_program_id);

        $this->runs->discard($run, $user);

        return response()->json(['data' => ['id' => $run->id, 'status' => 'DISCARDED']]);
    }

    private function serializeRun(PromotionRun $r): array
    {
        return [
            'id' => $r->id,
            'major_program' => $r->majorProgram !== null ? ['id' => $r->majorProgram->id, 'name' => $r->majorProgram->name] : null,
            'source_session' => $r->sourceSession !== null ? ['id' => $r->sourceSession->id, 'name' => $r->sourceSession->name] : null,
            'target_session' => $r->targetSession !== null ? ['id' => $r->targetSession->id, 'name' => $r->targetSession->name] : null,
            'missing_grades' => $r->missing_grades,
            'status' => $r->status,
            'progress' => ['processed' => $r->processed, 'total' => $r->total],
            'counts' => (object) ($r->counts ?? []),
            'exception_count' => $r->exception_count,
            'override_count' => $r->override_count,
            'created_by' => $r->createdBy !== null ? ['id' => $r->createdBy->id, 'name' => trim(($r->createdBy->first_name ?? '') . ' ' . ($r->createdBy->last_name ?? ''))] : null,
            'created_at' => optional($r->created_at)?->toISOString(),
            'committed_by' => $r->committedBy !== null ? ['id' => $r->committedBy->id, 'name' => trim(($r->committedBy->first_name ?? '') . ' ' . ($r->committedBy->last_name ?? ''))] : null,
            'committed_at' => optional($r->committed_at)?->toISOString(),
            'reversed_by' => $r->reversedBy !== null ? ['id' => $r->reversedBy->id, 'name' => trim(($r->reversedBy->first_name ?? '') . ' ' . ($r->reversedBy->last_name ?? ''))] : null,
            'reversed_at' => optional($r->reversed_at)?->toISOString(),
            'reverse_reason' => $r->reverse_reason,
            'is_reversible' => $r->status === 'COMMITTED' ? $r->isReversible() : false,
            'error' => $r->error,
            // Two-phase progression (2026-11-24): a commit that failed its readiness re-check stores the checklist in `error` as JSON.
            'error_readiness' => $this->errorReadiness($r->error),
            'locked_session' => (bool) $r->locked_session,
            'locked_semester_ids' => array_values(array_map('intval', $r->locked_semester_ids ?? [])),
            'level_adjusted_count' => (int) $r->level_adjusted_count,
        ];
    }

    private function errorReadiness(?string $error): ?array
    {
        if ($error === null || ! str_starts_with($error, '{')) {
            return null;
        }
        $decoded = json_decode($error, true);

        return is_array($decoded) && isset($decoded['readiness']) ? $decoded['readiness'] : null;
    }

    private function serializeItem(PromotionRunItem $i): array
    {
        return [
            'id' => $i->id,
            'student' => $i->student !== null ? ['id' => $i->student->id, 'matric_number' => $i->student->matric_number, 'name' => trim(($i->student->user?->first_name ?? '') . ' ' . ($i->student->user?->last_name ?? ''))] : null,
            'student_status' => $i->student?->status,
            'program' => $i->program !== null ? ['id' => $i->program->id, 'name' => $i->program->name] : null,
            'current_level' => $i->currentLevel !== null ? ['id' => $i->currentLevel->id, 'name' => $i->currentLevel->name, 'numeric_value' => $i->currentLevel->numeric_value] : null,
            'proposed_next_level' => $i->proposedNextLevel !== null ? ['id' => $i->proposedNextLevel->id, 'name' => $i->proposedNextLevel->name, 'numeric_value' => $i->proposedNextLevel->numeric_value] : null,
            'system_outcome' => $i->system_outcome,
            'final_outcome' => $i->final_outcome,
            'is_overridden' => $i->isOverridden(),
            'override_reason' => $i->override_reason,
            'overridden_by' => $i->overridden_by,
            'gpa' => $i->gpa !== null ? (string) $i->gpa : null,
            'cgpa' => $i->cgpa !== null ? (string) $i->cgpa : null,
            'outstanding_carryover_units' => $i->outstanding_carryover_units,
            'financial_status' => $i->financial_status,
            'outstanding_amount' => $i->outstanding_amount !== null ? (string) $i->outstanding_amount : null,
            'exception_codes' => $i->exception_codes ?? [],
            // Two-phase progression (2026-11-24) — what the commit reconciled against phase 1.
            'provisional_level' => $i->provisionalLevel !== null ? ['id' => $i->provisionalLevel->id, 'name' => $i->provisionalLevel->name, 'numeric_value' => $i->provisionalLevel->numeric_value] : null,
            'level_adjusted' => (bool) $i->level_adjusted,
            'dropped_enrollment_count' => count($i->dropped_enrollment_ids ?? []),
            'cancelled_invoice_count' => count($i->cancelled_invoice_ids ?? []),
            'created_invoice_count' => count($i->created_invoice_ids ?? []),
            'fee_adjustment_needed' => (bool) $i->fee_adjustment_needed,
        ];
    }
}
