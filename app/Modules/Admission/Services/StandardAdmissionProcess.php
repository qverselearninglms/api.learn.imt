<?php

namespace App\Modules\Admission\Services;

use Illuminate\Support\Facades\DB;

/**
 * The standard admission PROCESS sequence (institution default), the same
 * one InstanceDefaultsSeeder writes. ensureDefault() puts it back only when
 * the institution has no active default PROCESS step at all - an applicant
 * must never land on "Admission process isn't configured yet" (2026-11-19).
 * Steps an admin switched off are left alone while any default is active.
 */
final class StandardAdmissionProcess
{
    /** @return list<array{key: string, order: int, label: string, type: string, config: array}> */
    public static function steps(): array
    {
        return [
            ['key' => 'major_program_choice', 'order' => 1, 'label' => 'Choose Your Major Program', 'type' => 'MAJOR_PROGRAM_CHOICE', 'config' => []],
            ['key' => 'CHOICE_PROGRAM', 'order' => 2, 'label' => 'Program Choice', 'type' => 'PROGRAM_CHOICE', 'config' => ['collectEntryMode' => true, 'collectStudyMode' => true, 'collectStartTerm' => true]],
            ['key' => 'APPLICATION_PAYMENT', 'order' => 3, 'label' => 'Application Payment', 'type' => 'PAYMENT', 'config' => ['feeCategory' => 'APPLICATION', 'allowInstallments' => false]],
            ['key' => 'APPLICATION_FORM', 'order' => 4, 'label' => 'Application Form', 'type' => 'FORM', 'config' => []],
            ['key' => 'ADMISSION_STATUS', 'order' => 5, 'label' => 'Admission Status', 'type' => 'DECISION', 'config' => ['showOfferExpiry' => true]],
            ['key' => 'ACCEPTANCE_FEE', 'order' => 6, 'label' => 'Acceptance Fee', 'type' => 'PAYMENT', 'config' => ['feeCategory' => 'ACCEPTANCE', 'allowInstallments' => false]],
            ['key' => 'TUITION_PAYMENT', 'order' => 7, 'label' => 'Tuition Payment', 'type' => 'PAYMENT', 'config' => ['feeCategory' => 'TUITION', 'allowInstallments' => true, 'minimumPercent' => 50]],
            ['key' => 'COMPLETED', 'order' => 8, 'label' => 'Complete', 'type' => 'COMPLETE', 'config' => ['message' => 'Your admission is complete.', 'ctaLabel' => 'Go to my courses', 'ctaHref' => '/student/courses']],
        ];
    }

    /** @return int steps written (0 when an active default already exists) */
    public static function ensureDefault(): int
    {
        $default = fn () => DB::table('admission_step_definitions')->where('group', 'PROCESS')
            ->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id');
        if ($default()->where('is_active', true)->exists()) {
            return 0;
        }
        $now = now();
        foreach (self::steps() as $step) {
            DB::table('admission_step_definitions')->updateOrInsert(
                ['group' => 'PROCESS', 'step_key' => $step['key'], 'program_category' => null, 'program_id' => null, 'major_program_id' => null],
                ['step_order' => $step['order'], 'label' => $step['label'], 'description' => null, 'is_required' => true, 'is_active' => true, 'stage_type' => $step['type'], 'config' => json_encode($step['config']), 'created_at' => $now, 'updated_at' => $now]
            );
        }

        return count(self::steps());
    }
}
