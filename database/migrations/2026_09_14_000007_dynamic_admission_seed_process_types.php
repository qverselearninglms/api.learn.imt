<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dynamic Admission, README.md §5 step 2 / SCHEMA_CHANGES.md §6 — sets
 * `stage_type`/`config` on the 7 existing institution-wide PROCESS rows,
 * exactly matching what they already do today (a FORM/DECISION/PAYMENT/
 * etc. classification, not a behavior change). Scoped to
 * program_category/program_id both null — the institution defaults —
 * since those are the only PROCESS rows that exist as of this migration;
 * any program/category-scoped PROCESS override created after this point
 * already goes through CreateAdmissionStepRequest, which requires `type`
 * from day one.
 */
return new class extends Migration
{
    private const SEED = [
        'CHOICE_PROGRAM' => ['PROGRAM_CHOICE', ['collectEntryMode' => true, 'collectStudyMode' => true, 'collectStartTerm' => true]],
        'APPLICATION_PAYMENT' => ['PAYMENT', ['feeCategory' => 'APPLICATION', 'allowInstallments' => false]],
        'APPLICATION_FORM' => ['FORM', []],
        'ADMISSION_STATUS' => ['DECISION', ['showOfferExpiry' => true]],
        'ACCEPTANCE_FEE' => ['PAYMENT', ['feeCategory' => 'ACCEPTANCE', 'allowInstallments' => false]],
        'TUITION_PAYMENT' => ['PAYMENT', ['feeCategory' => 'TUITION', 'allowInstallments' => true, 'minimumPercent' => 50]],
        'COMPLETED' => ['COMPLETE', ['message' => 'Your admission is complete.', 'ctaLabel' => 'Go to my courses', 'ctaHref' => '/student/courses']],
    ];

    public function up(): void
    {
        foreach (self::SEED as $stepKey => [$type, $config]) {
            DB::table('admission_step_definitions')
                ->where('group', 'PROCESS')
                ->where('step_key', $stepKey)
                ->whereNull('program_category')
                ->whereNull('program_id')
                ->update(['stage_type' => $type, 'config' => json_encode($config)]);
        }
    }

    public function down(): void
    {
        DB::table('admission_step_definitions')
            ->where('group', 'PROCESS')
            ->whereIn('step_key', array_keys(self::SEED))
            ->whereNull('program_category')
            ->whereNull('program_id')
            ->update(['stage_type' => null, 'config' => null]);
    }
};
