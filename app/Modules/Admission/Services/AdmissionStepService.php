<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\Program;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * MISSING_BACKEND_APIS.md §2.2 — see the migration's docblock for why this
 * exists with no canonical schema.prisma entry (same situation as its
 * sibling AdmissionCycle feature). admission_step_registry_workflow.md's
 * "Validation the backend should enforce" section is why delete()/update()
 * below reject touching a required=true row's enabled state, and why
 * delete() also refuses to empty out a group entirely — the dummy
 * frontend service enforced neither, and a real backend must not trust
 * the client on either count.
 */
class AdmissionStepService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly AdmissionSequenceRuleService $sequenceRules,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function create(array $payload, User $admin): AdmissionStepDefinition
    {
        return DB::transaction(function () use ($payload, $admin) {
            $step = AdmissionStepDefinition::query()->create([
                'group' => $payload['group'],
                'step_key' => $payload['key'],
                'step_order' => $payload['order'],
                'label' => $payload['label'],
                'description' => $payload['description'] ?? null,
                'icon' => $payload['icon'] ?? null,
                'is_required' => $payload['isRequired'] ?? true,
                'is_active' => $payload['isActive'] ?? true,
                'program_category' => $payload['programCategory'] ?? null,
                'program_id' => $payload['programId'] ?? null,
                'major_program_id' => $payload['majorProgramId'] ?? null,
                'stage_type' => $payload['type'] ?? null,
                'config' => $payload['config'] ?? null,
            ]);

            $this->guardMajorProgramChoiceScope($step);

            if ($step->group === 'PROCESS') {
                $this->validateStageSequence($step);
            }

            $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'AdmissionStepDefinition', 'entityId' => $step->id, 'newValues' => $payload]);

            return $step;
        });
    }

    /** @param array<string, mixed> $payload */
    public function update(AdmissionStepDefinition $step, array $payload, User $admin): AdmissionStepDefinition
    {
        if ($step->isRequired() && array_key_exists('isActive', $payload) && $payload['isActive'] === false) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, "Step '{$step->step_key}' is required and cannot be disabled.");
        }

        return DB::transaction(function () use ($step, $payload, $admin) {
            $old = $step->only(['step_order', 'label', 'description', 'icon', 'is_required', 'is_active', 'program_category', 'program_id', 'major_program_id']);

            $updates = [];
            foreach ([
                'order' => 'step_order',
                'label' => 'label',
                'description' => 'description',
                'icon' => 'icon',
                'isRequired' => 'is_required',
                'isActive' => 'is_active',
                // B2 (2026-09-14) — re-scoping a step no longer requires
                // deleting and recreating it. Uniqueness against the row's
                // own (immutable) group/key is enforced in
                // UpdateAdmissionStepRequest::withValidator() before this runs.
                'programCategory' => 'program_category',
                'programId' => 'program_id',
                'majorProgramId' => 'major_program_id',
                'config' => 'config',
            ] as $input => $column) {
                if (array_key_exists($input, $payload)) {
                    $updates[$column] = $payload[$input];
                }
            }

            $step->update($updates);
            $step = $step->fresh();

            $this->guardMajorProgramChoiceScope($step);

            if ($step->group === 'PROCESS') {
                $this->validateStageSequence($step);
            }

            $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AdmissionStepDefinition', 'entityId' => $step->id, 'oldValues' => $old, 'newValues' => $payload]);

            return $step->fresh();
        });
    }

    public function delete(AdmissionStepDefinition $step, User $admin): void
    {
        if ($step->isRequired()) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, "Step '{$step->step_key}' is required and cannot be deleted.");
        }

        $remainingInGroup = AdmissionStepDefinition::query()->where('group', $step->group)->where('id', '!=', $step->id)->count();
        abort_if($remainingInGroup === 0, Response::HTTP_BAD_REQUEST, "Cannot delete the last remaining step in the '{$step->group}' group.");

        DB::transaction(function () use ($step, $admin) {
            $old = $step->only(['group', 'step_key', 'step_order', 'label']);
            $group = $step->group;
            $programCategory = $step->program_category;
            $programId = $step->program_id;
            $majorProgramId = $step->major_program_id;
            $stepId = $step->id;
            $step->delete();

            if ($group === 'PROCESS') {
                $this->validateStageSequenceForScope($programCategory, $programId, $majorProgramId, $stepId);
            }

            $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'AdmissionStepDefinition', 'entityId' => $stepId, 'oldValues' => $old]);
        });
    }

    /**
     * Dynamic Admission, API_CONTRACTS.md §2.3 — order/shape rules for the
     * PROCESS group, checked "per resolved scope": the merged effective
     * sequence for whatever program this write's scope resolves to (its
     * own programId if set, else a representative program in its
     * programCategory if any exists yet, else the institution-wide
     * default sequence). A category-only row with no program created in
     * that category yet has nothing concrete to resolve against, so
     * nothing to validate until one exists.
     */
    private function validateStageSequence(AdmissionStepDefinition $step): void
    {
        $this->validateStageSequenceForScope($step->program_category, $step->program_id, $step->major_program_id, null);
    }

    private function validateStageSequenceForScope(?string $programCategory, ?int $programId, ?int $majorProgramId, ?int $excludeStepId): void
    {
        $resolveFor = $programId;

        if ($resolveFor === null && $programCategory !== null) {
            $resolveFor = Program::query()->where('program_category', $programCategory)->value('id');
        }

        $sequence = $this->resolveEffective('PROCESS', $resolveFor, $majorProgramId);
        if ($excludeStepId !== null) {
            $sequence = $sequence->reject(fn(AdmissionStepDefinition $s) => $s->id === $excludeStepId)->values();
        }

        $reasons = [];
        $types = $sequence->pluck('stage_type')->all();

        // A24 — the 3 Integrity checks (duplicate-type; MULTIPLE_COMPLETE/
        // MULTIPLE_FORM/MULTIPLE_DECISION here) stay permanently enforced,
        // never gated by a rule setting. Every check below that IS gated
        // resolves against $majorProgramId — this method's own scope
        // parameter, not the excluded step's — since the rule setting
        // applies to the SEQUENCE being validated, not any one row in it.
        $completeCount = count(array_filter($types, fn($t) => $t === 'COMPLETE'));
        if ($completeCount > 1) {
            $reasons[] = 'MULTIPLE_COMPLETE';
        } elseif ($completeCount === 1 && end($types) !== 'COMPLETE' && $this->sequenceRules->isRuleEnabled('COMPLETE_MUST_BE_LAST', $majorProgramId)) {
            $reasons[] = 'COMPLETE_NOT_LAST';
        }

        if (count(array_filter($types, fn($t) => $t === 'FORM')) > 1) {
            $reasons[] = 'MULTIPLE_FORM';
        }
        if (count(array_filter($types, fn($t) => $t === 'DECISION')) > 1) {
            $reasons[] = 'MULTIPLE_DECISION';
        }

        $programChoiceIndex = array_search('PROGRAM_CHOICE', $types, true);
        $formIndex = array_search('FORM', $types, true);
        if ($programChoiceIndex !== false && $formIndex !== false && $formIndex < $programChoiceIndex && $this->sequenceRules->isRuleEnabled('FORM_AFTER_PROGRAM_CHOICE', $majorProgramId)) {
            $reasons[] = 'FORM_BEFORE_PROGRAM_CHOICE';
        }

        // A16 — the applicant must narrow to a major program before picking
        // a specific program under it, same reasoning as FORM_BEFORE_PROGRAM_CHOICE.
        $majorProgramChoiceIndex = array_search('MAJOR_PROGRAM_CHOICE', $types, true);
        if ($programChoiceIndex !== false && $majorProgramChoiceIndex !== false && $programChoiceIndex < $majorProgramChoiceIndex && $this->sequenceRules->isRuleEnabled('PROGRAM_CHOICE_AFTER_MAJOR_PROGRAM_CHOICE', $majorProgramId)) {
            $reasons[] = 'PROGRAM_CHOICE_BEFORE_MAJOR_PROGRAM_CHOICE';
        }

        // A22 — it's the stage that decides which major program's steps
        // apply, so nothing can meaningfully precede it in any resolved
        // sequence it appears in.
        if ($majorProgramChoiceIndex !== false && $majorProgramChoiceIndex !== 0 && $this->sequenceRules->isRuleEnabled('MAJOR_PROGRAM_CHOICE_MUST_BE_FIRST', $majorProgramId)) {
            $reasons[] = 'MAJOR_PROGRAM_CHOICE_NOT_FIRST';
        }

        $decisionIndex = array_search('DECISION', $types, true);
        $acceptanceAfterDecisionEnabled = $this->sequenceRules->isRuleEnabled('ACCEPTANCE_PAYMENT_AFTER_DECISION', $majorProgramId);
        $tuitionAfterDecisionEnabled = $this->sequenceRules->isRuleEnabled('TUITION_PAYMENT_AFTER_DECISION', $majorProgramId);
        foreach ($sequence as $i => $s) {
            if ($s->stage_type !== 'PAYMENT') {
                continue;
            }
            $feeCategory = $s->config['feeCategory'] ?? null;
            if ($feeCategory === 'ACCEPTANCE' && $decisionIndex !== false && $i < $decisionIndex && $acceptanceAfterDecisionEnabled) {
                $reasons[] = 'ACCEPTANCE_PAYMENT_BEFORE_DECISION';
            }
            if ($feeCategory === 'TUITION' && $decisionIndex !== false && $i < $decisionIndex && $tuitionAfterDecisionEnabled) {
                $reasons[] = 'TUITION_PAYMENT_BEFORE_DECISION';
            }
        }

        if ($reasons !== []) {
            throw new HttpException(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'INVALID_STAGE_SEQUENCE: ' . implode(', ', array_unique($reasons))
            );
        }
    }

    /**
     * A22 — MAJOR_PROGRAM_CHOICE is the stage that decides which major
     * program's steps apply, so scoping IT to one specific major program
     * (or category/program) is a contradiction: it could never be reached
     * from any other major program's sequence. Checked against the row's
     * final, post-write state (so it covers both create and update).
     */
    private function guardMajorProgramChoiceScope(AdmissionStepDefinition $step): void
    {
        if (
            $step->stage_type === 'MAJOR_PROGRAM_CHOICE'
            && ($step->program_category !== null || $step->program_id !== null || $step->major_program_id !== null)
        ) {
            throw new HttpException(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'INVALID_STAGE_SEQUENCE: MAJOR_PROGRAM_CHOICE_SCOPED'
            );
        }
    }

    /**
     * A23, Dynamic Admission SCHEMA_CHANGES.md §2c (2026-09-15) — full
     * major-program decoupling, superseding A22's fallback behavior.
     * Direct product instruction: "the major programs are completely
     * different programs with no ties to each other... they are not meant
     * to be connected in any way." Two entirely different cascades:
     *
     * `$majorProgramId` resolves to non-null (given explicitly by the
     * caller — NOT auto-derived from `$programId` here; see the note
     * below): resolve ONLY among rows
     * belonging to that major program — a `programId`-scoped row for a
     * program under it (most specific), else a `majorProgramId`-scoped row
     * matching it. `programCategory` and the institution default
     * (everything null) are NOT consulted at all — a key with no row of
     * its own for this major program is simply absent from the result, no
     * substitute served. This is the one deliberate exception to
     * "most specific wins, broader is the fallback" everywhere else in
     * this codebase: there is no broader scope for a major program to
     * fall back to, by design.
     *
     * `$majorProgramId` is null (the caller's own default — this method
     * deliberately does NOT auto-derive it from `$programId` the way A22
     * briefly did): unchanged from before A22/A23 existed — institution
     * default, then category, then program, each overlay replacing
     * same-key rows. This is what a deployment with zero or one major
     * program keeps using forever, AND what a caller like
     * `validateStageSequenceForScope()` needs for a category/program-only
     * step — auto-deriving here would silently route a plain
     * category-scoped step's validation through the decoupled cascade of
     * whatever major program its representative program happens to
     * belong to, which is wrong: that step has no `majorProgramId` of its
     * own and was never meant to resolve through that cascade. Callers
     * that DO want "resolve as this program's applicant would see it,
     * decoupled" (the public `effective` endpoint reading a real
     * `?majorProgramId=`, `AdmissionStageProgressService::resolve()` for
     * the current applicant) compute and pass `$majorProgramId`
     * themselves from the program/choice they already have in hand.
     *
     * BACKEND_WORK_STILL_NEEDED (2026-09-14) B8a — within EITHER cascade,
     * the most specific row for a key wins WHETHER OR NOT it's active, and
     * an inactive winner drops that key from the result entirely (not a
     * fall-through) — unchanged by A23, applies identically in both paths.
     *
     * @return Collection<int, AdmissionStepDefinition> ordered by step_order
     */
    public function resolveEffective(string $group, ?int $programId, ?int $majorProgramId = null): Collection
    {
        // A major program with no steps of its own in this group uses the
        // institution default (2026-11-19): an applicant on "ODL Programs",
        // which had no PROCESS steps, saw "Admission process isn't
        // configured yet" once their application tied them to it.
        if ($majorProgramId !== null && ! AdmissionStepDefinition::query()->where('group', $group)->where('major_program_id', $majorProgramId)->whereNull('program_id')->where('is_active', true)->exists()) {
            $majorProgramId = null;
        }

        if ($majorProgramId !== null) {
            $resolved = AdmissionStepDefinition::query()
                ->where('group', $group)
                ->where('major_program_id', $majorProgramId)
                ->whereNull('program_id')
                ->get()
                ->keyBy('step_key');

            if ($programId !== null) {
                AdmissionStepDefinition::query()
                    ->where('group', $group)
                    ->where('program_id', $programId)
                    ->get()
                    ->each(fn(AdmissionStepDefinition $step) => $resolved->put($step->step_key, $step));
            }

            return $resolved->filter(fn(AdmissionStepDefinition $step) => $step->is_active)->values()->sortBy('step_order')->values();
        }

        $resolved = AdmissionStepDefinition::query()
            ->where('group', $group)
            ->whereNull('program_category')
            ->whereNull('program_id')
            ->whereNull('major_program_id')
            ->get()
            ->keyBy('step_key');

        if ($programId !== null) {
            $programCategory = Program::query()->where('id', $programId)->value('program_category');

            if ($programCategory !== null) {
                AdmissionStepDefinition::query()
                    ->where('group', $group)
                    ->where('program_category', $programCategory)
                    ->whereNull('program_id')
                    ->whereNull('major_program_id')
                    ->get()
                    ->each(fn(AdmissionStepDefinition $step) => $resolved->put($step->step_key, $step));
            }

            AdmissionStepDefinition::query()
                ->where('group', $group)
                ->where('program_id', $programId)
                ->get()
                ->each(fn(AdmissionStepDefinition $step) => $resolved->put($step->step_key, $step));
        }

        return $resolved->filter(fn(AdmissionStepDefinition $step) => $step->is_active)->values()->sortBy('step_order')->values();
    }

    /**
     * @param array<int, int> $orderedIds Array position (1-indexed) becomes the new step_order, scoped to $group.
     * @return \Illuminate\Support\Collection<int, AdmissionStepDefinition>
     */
    public function reorder(string $group, array $orderedIds, User $admin): \Illuminate\Support\Collection
    {
        DB::transaction(function () use ($orderedIds, $group) {
            foreach ($orderedIds as $index => $id) {
                AdmissionStepDefinition::query()->where('id', $id)->update(['step_order' => $index + 1]);
            }

            if ($group === 'PROCESS') {
                // The reordered rows can span more than one scope at once
                // (institution defaults mixed with category/program
                // overrides all sharing one group) — validate every
                // distinct scope touched, not just one.
                $scopes = AdmissionStepDefinition::query()
                    ->whereIn('id', $orderedIds)
                    ->get(['program_category', 'program_id'])
                    ->unique(fn($s) => $s->program_category . ':' . $s->program_id);

                foreach ($scopes as $scope) {
                    $this->validateStageSequenceForScope($scope->program_category, $scope->program_id, null);
                }
            }
        });

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AdmissionStepDefinition', 'entityId' => 0, 'newValues' => ['group' => $group, 'reorderedIds' => $orderedIds]]);

        return AdmissionStepDefinition::query()->whereIn('id', $orderedIds)->orderBy('step_order')->get();
    }
}
