<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Production 2026-11-19: admins reviewing an application saw no passport and
 * no documents. The applicant's major program form had no Documents step, so
 * nothing was asked for and nothing was kept. Every major program form that
 * does not ask for the passport photograph gets the standard Documents step
 * (as seeded by 2026_09_14_000008, same as Polynek): passport (required),
 * First School Leaving Certificate, O-Level result, other documents.
 *
 * - no DOCUMENTS row for the major program -> the step and its fields are added, last on the form;
 * - a row that is switched off -> switched on;
 * - missing standard document questions -> added.
 * Major programs that already ask for the passport are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $standard = [
            ['key' => 'passport', 'label' => 'Passport Photograph', 'type' => 'FILE', 'order' => 1, 'is_required' => true, 'locked_required' => true, 'system_key' => 'passport', 'validation' => json_encode(['accept' => 'IMAGE', 'maxSizeMb' => 5])],
            ['key' => 'first_school_leaving', 'label' => 'First School Leaving Certificate', 'type' => 'FILE', 'order' => 2, 'system_key' => 'firstSchoolLeaving', 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5])],
            ['key' => 'o_level', 'label' => 'O-Level Result', 'type' => 'FILE', 'order' => 3, 'system_key' => 'oLevel', 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5])],
            ['key' => 'other_documents', 'label' => 'Other Documents', 'type' => 'FILE', 'order' => 4, 'system_key' => 'otherDocuments', 'repeatable' => true, 'validation' => json_encode(['accept' => 'DOCUMENT', 'maxSizeMb' => 5, 'multiple' => true, 'maxItems' => 5])],
        ];
        $fields = array_map(fn (array $f) => array_merge([
            'is_required' => false, 'is_active' => true, 'locked_required' => false,
            'width' => 'FULL', 'repeatable' => false, 'system_key' => null,
        ], $f), $standard);

        $default = DB::table('admission_step_definitions')
            ->where('group', 'FORM')->where('step_key', 'DOCUMENTS')
            ->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id')
            ->first();

        $majorPrograms = DB::table('admission_step_definitions')
            ->where('group', 'FORM')->whereNotNull('major_program_id')->whereNull('program_id')
            ->distinct()->pluck('major_program_id');

        $now = now();
        foreach ($majorPrograms as $majorProgramId) {
            $asksPassport = DB::table('admission_form_fields as f')
                ->join('admission_step_definitions as s', 's.id', '=', 'f.admission_step_definition_id')
                ->where('s.group', 'FORM')->where('s.major_program_id', $majorProgramId)->whereNull('s.program_id')
                ->where('s.is_active', true)->where('f.is_active', true)
                ->where('f.type', 'FILE')->where(fn ($q) => $q->where('f.system_key', 'passport')->orWhere('f.key', 'passport'))
                ->exists();
            if ($asksPassport) {
                continue;
            }

            $step = DB::table('admission_step_definitions')
                ->where('group', 'FORM')->where('step_key', 'DOCUMENTS')
                ->where('major_program_id', $majorProgramId)->whereNull('program_id')
                ->first();
            if ($step === null) {
                $last = (int) DB::table('admission_step_definitions')
                    ->where('group', 'FORM')->where('major_program_id', $majorProgramId)->whereNull('program_id')
                    ->max('step_order');
                $stepId = DB::table('admission_step_definitions')->insertGetId([
                    'group' => 'FORM', 'step_key' => 'DOCUMENTS',
                    'label' => $default->label ?? 'Documents',
                    'description' => $default->description ?? 'Upload your passport photograph and documents',
                    'icon' => $default->icon ?? 'Paperclip',
                    'is_required' => true, 'is_active' => true,
                    'major_program_id' => $majorProgramId, 'step_order' => $last + 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $stepId = $step->id;
                if (! $step->is_active) {
                    DB::table('admission_step_definitions')->where('id', $stepId)->update(['is_active' => true, 'updated_at' => $now]);
                }
            }

            $existing = DB::table('admission_form_fields')->where('admission_step_definition_id', $stepId)->get(['id', 'key', 'system_key', 'is_active']);
            foreach ($fields as $f) {
                $have = $existing->first(fn ($e) => $e->key === $f['key'] || ($e->system_key !== null && $e->system_key === $f['system_key']));
                if ($have !== null) {
                    // The passport is required; a switched-off one is switched back on.
                    if ($f['key'] === 'passport' && ! $have->is_active) {
                        DB::table('admission_form_fields')->where('id', $have->id)->update(['is_active' => true, 'updated_at' => $now]);
                    }
                    continue;
                }
                DB::table('admission_form_fields')->insert($f + ['admission_step_definition_id' => $stepId, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
    }
};
