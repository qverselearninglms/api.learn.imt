<?php

use App\Models\Academic\MajorProgram;
use App\Models\Admission\AdmissionFormField;
use App\Models\Admission\AdmissionStepDefinition;
use Illuminate\Database\Migrations\Migration;

/**
 * A23, Dynamic Admission SCHEMA_CHANGES.md §2c (2026-09-15) — the
 * "backend backfill first" migration option, run BEFORE the resolution
 * rule (AdmissionStepService::resolveEffective()) stops falling back
 * from a major program to programCategory/the institution default.
 *
 * For every currently-active MajorProgram, copies every institution-
 * default PROCESS/FORM step (group=PROCESS|FORM, programCategory/
 * programId/majorProgramId all null) into an explicit row scoped to
 * that major program — same step_key/order/label/description/icon/
 * isRequired/isActive/type/config, just majorProgramId set — and, for
 * FORM steps, copies their fields too (two-pass, so REPEATING_GROUP
 * children get re-pointed at their copy's own parent, not the
 * original's). This preserves today's exact resolved sequence for
 * every major program at the moment the resolution rule flips —
 * without it, every major program's admission process would show
 * nothing until an admin manually re-added each step by hand.
 *
 * MAJOR_PROGRAM_CHOICE is deliberately excluded — it must always stay
 * institution-default (AdmissionStepService::guardMajorProgramChoiceScope()
 * already rejects a scoped copy of it outright; it's the stage that
 * decides which major program's steps apply, so it can never itself
 * belong to one).
 *
 * Idempotent (skip-if-already-scoped-for-this-major-program), safe to
 * re-run — matches this project's established migration convention
 * (e.g. 2026_09_12_000001's base-type seed).
 */
return new class extends Migration
{
    public function up(): void
    {
        $activeMajorPrograms = MajorProgram::query()->where('is_active', true)->get();

        foreach ($activeMajorPrograms as $majorProgram) {
            $this->backfillProcessSteps($majorProgram);
            $this->backfillFormSteps($majorProgram);
        }
    }

    private function backfillProcessSteps(MajorProgram $majorProgram): void
    {
        $defaults = AdmissionStepDefinition::query()
            ->where('group', 'PROCESS')
            ->whereNull('program_category')
            ->whereNull('program_id')
            ->whereNull('major_program_id')
            ->where('stage_type', '!=', 'MAJOR_PROGRAM_CHOICE')
            ->get();

        foreach ($defaults as $default) {
            $alreadyScoped = AdmissionStepDefinition::query()
                ->where('group', 'PROCESS')
                ->where('step_key', $default->step_key)
                ->where('major_program_id', $majorProgram->id)
                ->whereNull('program_category')
                ->whereNull('program_id')
                ->exists();

            if ($alreadyScoped) {
                continue;
            }

            $copy = $default->replicate();
            $copy->major_program_id = $majorProgram->id;
            $copy->created_at = now();
            $copy->updated_at = now();
            $copy->save();
        }
    }

    private function backfillFormSteps(MajorProgram $majorProgram): void
    {
        $defaults = AdmissionStepDefinition::query()
            ->where('group', 'FORM')
            ->whereNull('program_category')
            ->whereNull('program_id')
            ->whereNull('major_program_id')
            ->get();

        foreach ($defaults as $default) {
            $alreadyScoped = AdmissionStepDefinition::query()
                ->where('group', 'FORM')
                ->where('step_key', $default->step_key)
                ->where('major_program_id', $majorProgram->id)
                ->whereNull('program_category')
                ->whereNull('program_id')
                ->exists();

            if ($alreadyScoped) {
                continue;
            }

            $copyStep = $default->replicate();
            $copyStep->major_program_id = $majorProgram->id;
            $copyStep->created_at = now();
            $copyStep->updated_at = now();
            $copyStep->save();

            $this->copyFields($default->id, $copyStep->id);
        }
    }

    private function copyFields(int $fromStepId, int $toStepId): void
    {
        $fields = AdmissionFormField::query()
            ->where('admission_step_definition_id', $fromStepId)
            ->where('is_active', true)
            ->orderBy('order')
            ->get();

        $idMap = [];

        foreach ($fields->whereNull('parent_field_id') as $field) {
            $copy = $field->replicate();
            $copy->admission_step_definition_id = $toStepId;
            $copy->parent_field_id = null;
            $copy->created_at = now();
            $copy->updated_at = now();
            $copy->save();
            $idMap[$field->id] = $copy->id;
        }

        foreach ($fields->whereNotNull('parent_field_id') as $field) {
            if (! isset($idMap[$field->parent_field_id])) {
                continue;
            }

            $copy = $field->replicate();
            $copy->admission_step_definition_id = $toStepId;
            $copy->parent_field_id = $idMap[$field->parent_field_id];
            $copy->created_at = now();
            $copy->updated_at = now();
            $copy->save();
        }
    }

    /**
     * Deliberately a no-op — this is additive, historical-record data.
     * Reversing it would mean guessing which scoped rows this specific
     * run created vs. ones an admin has since edited by hand; safer to
     * leave them than risk deleting real configuration.
     */
    public function down(): void
    {
    }
};
