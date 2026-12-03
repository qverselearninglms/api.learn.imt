<?php

namespace App\Modules\Result\Controllers;

use App\Models\Academic\Program;
use App\Models\Result\Grade;
use App\Models\Result\GradeScale;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Exceptions\ResultException;
use App\Modules\Result\Requests\CreateGradeScaleForSchemeRequest;
use App\Modules\Result\Requests\CreateGradingSchemeRequest;
use App\Modules\Result\Requests\ProgramSchemeOverrideRequest;
use App\Modules\Result\Requests\ResultPolicyRequest;
use App\Modules\Result\Requests\UpdateGradingSchemeRequest;
use App\Modules\Result\Requests\UpdateSchemeGradeScaleRequest;
use App\Modules\Result\Services\ResultScope;
use App\Modules\Result\Services\SchemeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contract C7 "Configuration": grading schemes (scoped by major program, null =
 * institution template that only SUPER_ADMIN may edit), nested grade scales with
 * the C4 validity rules, program override, scheme resolution, result policies.
 */
class ResultConfigController extends ResultBaseController
{
    public function __construct(private readonly SchemeResolver $schemes, private readonly ResultScope $scope, private readonly AuditService $audit)
    {
    }

    // ── schemes ───────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $user = $this->need($request, 'results.view');
        $query = GradingScheme::query()->orderBy('name');

        if ($request->filled('majorProgramId')) {
            $query->where(fn ($q) => $q->where('major_program_id', $request->integer('majorProgramId'))->orWhereNull('major_program_id'));
        }
        $this->limitToScope($query, $user);

        return response()->json(['data' => $query->get()->map(fn ($s) => $this->serializeScheme($s))->all()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $user = $this->need($request, 'results.view');

        return response()->json(['data' => $this->serializeScheme($this->visible($user, $id))]);
    }

    public function store(CreateGradingSchemeRequest $request): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $majorProgramId = $request->input('majorProgramId');
        $this->assertCanWrite($user, $majorProgramId);

        $p = $request->validated();
        $scheme = GradingScheme::query()->create([
            'name' => $p['name'], 'scheme_type' => $p['schemeType'], 'pass_mark' => $p['passMark'] ?? null,
            'ca_weight_percent' => $p['caWeightPercent'] ?? null, 'exam_weight_percent' => $p['examWeightPercent'] ?? null,
            'is_active' => true, 'major_program_id' => $majorProgramId,
        ]);
        $this->audit->log(['userId' => $user->id, 'action' => 'CREATE', 'entityType' => 'GradingScheme', 'entityId' => $scheme->id, 'newValues' => $scheme->only(['name', 'scheme_type', 'pass_mark', 'ca_weight_percent', 'exam_weight_percent', 'major_program_id'])]);

        return response()->json(['data' => $this->serializeScheme($scheme)], Response::HTTP_CREATED);
    }

    public function update(UpdateGradingSchemeRequest $request, int $id): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $scheme = $this->visible($user, $id);
        $this->assertCanWrite($user, $scheme->major_program_id);

        $p = $request->validated();
        $map = ['name' => 'name', 'schemeType' => 'scheme_type', 'passMark' => 'pass_mark', 'caWeightPercent' => 'ca_weight_percent', 'examWeightPercent' => 'exam_weight_percent', 'isActive' => 'is_active'];
        $changes = [];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $p)) {
                $changes[$col] = $p[$in];
            }
        }
        if (isset($changes['name']) && GradingScheme::query()->where('name', $changes['name'])->where('id', '!=', $scheme->id)->exists()) {
            throw ValidationException::withMessages(['name' => ['This name is already taken.']]);
        }

        $old = $scheme->only(array_keys($changes));
        $scheme->update($changes);
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'GradingScheme', 'entityId' => $scheme->id, 'oldValues' => $old, 'newValues' => $changes]);

        return response()->json(['data' => $this->serializeScheme($scheme->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $scheme = $this->visible($user, $id);
        $this->assertCanWrite($user, $scheme->major_program_id);

        if (Grade::query()->where('grading_scheme_id', $scheme->id)->exists() || Program::query()->where('grading_scheme_id', $scheme->id)->exists()
            || ResultPolicy::query()->where('default_grading_scheme_id', $scheme->id)->exists()) {
            throw ResultException::make('SCHEME_IN_USE', 'This grading scheme is referenced by grades, programs or a result policy.');
        }

        $this->scalesOf($scheme)->delete();
        $scheme->delete();
        $this->audit->log(['userId' => $user->id, 'action' => 'DELETE', 'entityType' => 'GradingScheme', 'entityId' => $id, 'oldValues' => $scheme->only(['name', 'scheme_type'])]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    // ── nested grade scales ───────────────────────────────────────────────

    public function scales(Request $request, int $id): JsonResponse
    {
        $user = $this->need($request, 'results.view');

        return response()->json(['data' => $this->schemes->scalesFor($this->visible($user, $id))->sortByDesc('min_score')->map(fn ($s) => $this->serializeScale($s))->values()->all()]);
    }

    public function storeScale(CreateGradeScaleForSchemeRequest $request, int $id): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $scheme = $this->visible($user, $id);
        $this->assertCanWrite($user, $scheme->major_program_id);
        $p = $request->validated();
        $this->assertNoOverlap($scheme, (float) $p['minScore'], (float) $p['maxScore'], null);

        $scale = GradeScale::query()->create([
            'grading_scheme_id' => $this->schemes->scaleOwnerId($scheme), 'grade' => strtoupper($p['grade']), 'min_score' => $p['minScore'],
            'max_score' => $p['maxScore'], 'grade_point' => $p['gradePoint'] ?? null, 'description' => $p['description'] ?? null,
        ]);
        $this->schemes->forgetScales($scheme->id);
        $this->audit->log(['userId' => $user->id, 'action' => 'CREATE', 'entityType' => 'GradeScale', 'entityId' => $scale->id, 'newValues' => $scale->only(['grade', 'min_score', 'max_score', 'grade_point'])]);

        return response()->json(['data' => $this->serializeScale($scale)], Response::HTTP_CREATED);
    }

    public function updateScale(UpdateSchemeGradeScaleRequest $request, int $id, int $scaleId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $scheme = $this->visible($user, $id);
        $this->assertCanWrite($user, $scheme->major_program_id);
        $scale = $this->scalesOf($scheme)->whereKey($scaleId)->first();
        abort_if($scale === null, Response::HTTP_NOT_FOUND, 'Grade scale not found.');

        $p = $request->validated();
        $min = (float) ($p['minScore'] ?? $scale->min_score);
        $max = (float) ($p['maxScore'] ?? $scale->max_score);
        if ($min > $max) {
            throw ValidationException::withMessages(['minScore' => ['minScore cannot exceed maxScore.']]);
        }
        $this->assertNoOverlap($scheme, $min, $max, $scale->id);

        $old = $scale->only(['grade', 'min_score', 'max_score', 'grade_point', 'description']);
        $scale->update(array_filter([
            'grade' => isset($p['grade']) ? strtoupper($p['grade']) : null, 'min_score' => $p['minScore'] ?? null, 'max_score' => $p['maxScore'] ?? null,
            'grade_point' => $p['gradePoint'] ?? null, 'description' => $p['description'] ?? null,
        ], static fn ($v) => $v !== null));
        $this->schemes->forgetScales($scheme->id);
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'GradeScale', 'entityId' => $scale->id, 'oldValues' => $old, 'newValues' => $scale->fresh()->only(['grade', 'min_score', 'max_score', 'grade_point', 'description'])]);

        return response()->json(['data' => $this->serializeScale($scale->fresh())]);
    }

    public function destroyScale(Request $request, int $id, int $scaleId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $scheme = $this->visible($user, $id);
        $this->assertCanWrite($user, $scheme->major_program_id);
        $scale = $this->scalesOf($scheme)->whereKey($scaleId)->first();
        abort_if($scale === null, Response::HTTP_NOT_FOUND, 'Grade scale not found.');

        if (Grade::query()->where('grade_scale_id', $scale->id)->exists()) {
            throw ResultException::make('SCALE_IN_USE', 'This grade scale is referenced by grades.');
        }
        $old = $scale->only(['grade', 'min_score', 'max_score']);
        $scale->delete();
        $this->schemes->forgetScales($scheme->id);
        $this->audit->log(['userId' => $user->id, 'action' => 'DELETE', 'entityType' => 'GradeScale', 'entityId' => $scaleId, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    // ── resolve, override, policies ───────────────────────────────────────

    public function resolve(Request $request): JsonResponse
    {
        $this->need($request, 'results.view');
        $request->validate(['programId' => ['required', 'integer', 'exists:programs,id']]);
        $resolved = $this->schemes->resolveForProgram(Program::query()->find($request->integer('programId')));

        return response()->json(['data' => ['scheme' => $resolved['scheme'] ? $this->serializeScheme($resolved['scheme']) : null, 'source' => $resolved['source']]]);
    }

    public function overrideProgram(ProgramSchemeOverrideRequest $request, int $programId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.schemes.manage');
        $program = Program::query()->find($programId);
        abort_if($program === null || ! $this->majorProgramVisible($user, $program->major_program_id), Response::HTTP_NOT_FOUND, 'Program not found.');

        $schemeId = $request->validated('gradingSchemeId');
        if ($schemeId !== null) {
            $scheme = $this->visible($user, (int) $schemeId);
            $this->assertUsable($scheme);
        }

        $old = $program->grading_scheme_id;
        $program->update(['grading_scheme_id' => $schemeId]);
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'Program', 'entityId' => $program->id, 'oldValues' => ['grading_scheme_id' => $old], 'newValues' => ['grading_scheme_id' => $schemeId]]);

        $resolved = $this->schemes->resolveForProgram($program->fresh());

        return response()->json(['data' => ['programId' => $program->id, 'gradingSchemeId' => $program->grading_scheme_id, 'effectiveScheme' => $resolved['scheme'] ? $this->serializeScheme($resolved['scheme']) : null, 'source' => $resolved['source']]]);
    }

    public function policy(Request $request, int $majorProgramId): JsonResponse
    {
        $user = $this->need($request, 'results.view');
        abort_unless($this->majorProgramVisible($user, $majorProgramId, true), Response::HTTP_NOT_FOUND, 'Major program not found.');

        return response()->json(['data' => $this->serializePolicy(ResultPolicy::forMajorProgram($majorProgramId))]);
    }

    public function updatePolicy(ResultPolicyRequest $request, int $majorProgramId): JsonResponse
    {
        $user = $this->needWrite($request, 'results.policies.manage');
        abort_unless($this->majorProgramVisible($user, $majorProgramId), Response::HTTP_NOT_FOUND, 'Major program not found.');
        $p = $request->validated();

        if (($p['defaultGradingSchemeId'] ?? null) !== null) {
            $this->assertUsable($this->visible($user, (int) $p['defaultGradingSchemeId']));
        }

        $policy = ResultPolicy::forMajorProgram($majorProgramId);
        $old = $policy->only(['default_grading_scheme_id', 'fee_gate_enabled', 'adjustment_approval_threshold', 'total_rounding', 'auto_pull_enabled']);
        $policy->update([
            'default_grading_scheme_id' => $p['defaultGradingSchemeId'] ?? null, 'fee_gate_enabled' => $p['feeGateEnabled'],
            'adjustment_approval_threshold' => $p['adjustmentApprovalThreshold'] ?? null, 'total_rounding' => $p['totalRounding'], 'auto_pull_enabled' => $p['autoPullEnabled'],
        ]);
        $this->audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'ResultPolicy', 'entityId' => $policy->id, 'oldValues' => $old, 'newValues' => $policy->fresh()->only(array_keys($old))]);

        return response()->json(['data' => $this->serializePolicy($policy->fresh())]);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** Schemes are visible if they are institution templates or belong to a major program in the caller's scope. */
    private function limitToScope($query, User $user): void
    {
        $mp = $user->majorProgramScope();
        if ($mp !== 'ALL') {
            $query->where(fn ($q) => $q->whereNull('major_program_id')->orWhereIn('major_program_id', collect($mp)->pluck('id')->all() ?: [0]));
        }
    }

    private function visible(User $user, int $id): GradingScheme
    {
        $query = GradingScheme::query()->whereKey($id);
        $this->limitToScope($query, $user);
        $scheme = $query->first();
        abort_if($scheme === null, Response::HTTP_NOT_FOUND, 'Grading scheme not found.');

        return $scheme;
    }

    /** Templates: SUPER_ADMIN only. Otherwise the scheme's major program must be in the caller's scope. */
    private function assertCanWrite(User $user, ?int $majorProgramId): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }
        abort_if($majorProgramId === null, Response::HTTP_FORBIDDEN, 'Only a super admin can edit institution-wide templates.');
        abort_unless($this->majorProgramVisible($user, $majorProgramId), Response::HTTP_NOT_FOUND, 'Major program not found.');
    }

    private function majorProgramVisible(User $user, ?int $majorProgramId, bool $viaOfferings = false): bool
    {
        $mp = $user->majorProgramScope();
        if ($mp === 'ALL' || $majorProgramId === null) {
            return true;
        }
        if (in_array($majorProgramId, collect($mp)->pluck('id')->all(), true)) {
            return true;
        }

        return $viaOfferings && $this->scope->offerings($user, $majorProgramId)->exists();
    }

    /** C4: a scheme can only be put to use (default / override) once it is valid. */
    private function assertUsable(GradingScheme $scheme): void
    {
        $problems = $this->schemes->validate($scheme);
        if ($problems !== []) {
            throw ValidationException::withMessages(['gradingSchemeId' => $problems]);
        }
    }

    private function assertNoOverlap(GradingScheme $scheme, float $min, float $max, ?int $ignoreId): void
    {
        if ($min > $max) {
            throw ValidationException::withMessages(['minScore' => ['minScore cannot exceed maxScore.']]);
        }
        $clash = $this->schemes->scalesFor($scheme)->first(fn (GradeScale $s) => $s->id !== $ignoreId && $min <= (float) $s->max_score && $max >= (float) $s->min_score);
        if ($clash !== null) {
            throw ValidationException::withMessages(['minScore' => ["Range overlaps existing grade {$clash->grade} ({$clash->min_score}-{$clash->max_score})."]]);
        }
    }

    private function scalesOf(GradingScheme $scheme)
    {
        return GradeScale::query()->where('grading_scheme_id', $this->schemes->scaleOwnerId($scheme));
    }

    private function serializeScheme(GradingScheme $s): array
    {
        $this->schemes->forgetScales($s->id);
        $problems = $this->schemes->validate($s);

        return [
            'id' => $s->id, 'name' => $s->name, 'schemeType' => $s->scheme_type, 'passMark' => $s->pass_mark !== null ? (float) $s->pass_mark : null,
            'caWeightPercent' => $s->ca_weight_percent, 'examWeightPercent' => $s->exam_weight_percent, 'isActive' => (bool) $s->is_active,
            'majorProgramId' => $s->major_program_id, 'isValid' => $problems === [], 'problems' => $problems,
            'gradeScales' => $this->schemes->scalesFor($s)->sortByDesc('min_score')->map(fn ($sc) => $this->serializeScale($sc))->values()->all(),
        ];
    }

    private function serializeScale(GradeScale $s): array
    {
        return ['id' => $s->id, 'grade' => $s->grade, 'minScore' => (float) $s->min_score, 'maxScore' => (float) $s->max_score, 'gradePoint' => $s->grade_point !== null ? (float) $s->grade_point : null, 'description' => $s->description];
    }

    private function serializePolicy(ResultPolicy $p): array
    {
        return [
            'majorProgramId' => (int) $p->major_program_id, 'defaultGradingSchemeId' => $p->default_grading_scheme_id, 'feeGateEnabled' => (bool) $p->fee_gate_enabled,
            'adjustmentApprovalThreshold' => $p->adjustment_approval_threshold !== null ? (float) $p->adjustment_approval_threshold : null,
            'totalRounding' => $p->total_rounding, 'autoPullEnabled' => (bool) $p->auto_pull_enabled,
        ];
    }
}
