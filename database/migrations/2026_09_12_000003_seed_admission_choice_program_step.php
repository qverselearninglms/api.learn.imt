<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026_08_26_000002 seeded the PROCESS group's 6 steps (APPLICATION_PAYMENT
 * order 1 .. COMPLETED order 6) but missed CHOICE_PROGRAM at order 0 — the
 * frontend's admissionConfig.ts DEFAULT_ADMISSION_STEPS has it as the very
 * first PROCESS step (applicant picks program/entry mode/study mode before
 * paying the application fee). Without this row, that step is unrecognized
 * by the admin config UI's known-step matching, same class of gap as the
 * rest of the registry.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('admission_step_definitions')->updateOrInsert(
            ['group' => 'PROCESS', 'step_key' => 'CHOICE_PROGRAM'],
            [
                'step_order' => 0,
                'label' => 'Choice Program',
                'description' => 'Applicant selects their desired program, entry mode, and study mode before paying the application fee.',
                'icon' => 'Settings',
                'is_required' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        DB::table('admission_step_definitions')->where('group', 'PROCESS')->where('step_key', 'CHOICE_PROGRAM')->delete();
    }
};
