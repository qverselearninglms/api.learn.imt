<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * admission_step_registry_workflow.md "Data model" — the frontend's
 * KNOWN_PROCESS_STEP_KEYS/KNOWN_FORM_STEP_KEYS constants (used to decide
 * whether a row is one of the built-in steps vs. a "Custom" one, and to
 * map a FORM row onto a real hand-built form-step component) are the
 * SCREAMING_SNAKE_CASE keys below — not the lowercase ones seeded by
 * 2026_08_25_000012. Renaming in place (not delete+recreate) preserves
 * each row's id, so any admin edits already made to label/order/etc.
 * survive the realignment.
 */
return new class extends Migration
{
    private const FORM_RENAMES = [
        'personal_information' => 'PERSONAL_INFO',
        'sponsor_information' => 'SPONSOR_INFO',
        'next_of_kin' => 'NEXT_OF_KIN',
        'documents' => 'DOCUMENTS',
        'qualification_fields' => 'QUALIFICATION_FIELDS',
        'exam_sitting' => 'EXAM_SITTING',
        'qualification_documents' => 'QUALIFICATION_DOCUMENTS',
        'program_selection' => 'PROGRAM_SELECTION',
    ];

    private const FORM_ICONS = [
        'PERSONAL_INFO' => 'User',
        'SPONSOR_INFO' => 'Users',
        'NEXT_OF_KIN' => 'Contact',
        'DOCUMENTS' => 'Paperclip',
        'QUALIFICATION_FIELDS' => 'GraduationCap',
        'EXAM_SITTING' => 'BookOpen',
        'QUALIFICATION_DOCUMENTS' => 'FileCheck',
        'PROGRAM_SELECTION' => 'ListChecks',
    ];

    private const FORM_REQUIRED = [
        'PERSONAL_INFO' => true, 'SPONSOR_INFO' => false, 'NEXT_OF_KIN' => true, 'DOCUMENTS' => true,
        'QUALIFICATION_FIELDS' => true, 'EXAM_SITTING' => false, 'QUALIFICATION_DOCUMENTS' => false,
        'PROGRAM_SELECTION' => true,
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::FORM_RENAMES as $oldKey => $newKey) {
            DB::table('admission_step_definitions')->where('step_key', $oldKey)->update([
                'group' => 'FORM',
                'step_key' => $newKey,
                'icon' => self::FORM_ICONS[$newKey],
                'is_required' => self::FORM_REQUIRED[$newKey],
                'updated_at' => $now,
            ]);
        }

        DB::table('admission_step_definitions')->updateOrInsert(
            ['group' => 'FORM', 'step_key' => 'REVIEW'],
            [
                'step_order' => 9,
                'label' => 'Review',
                'description' => 'Final review of all entered information before submission.',
                'icon' => 'Eye',
                'is_required' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        foreach ([
            ['step_key' => 'APPLICATION_PAYMENT', 'step_order' => 1, 'label' => 'Application Payment', 'description' => 'Pay the ₦10,000 application fee to unlock the application form.', 'icon' => 'CreditCard', 'is_required' => false],
            ['step_key' => 'APPLICATION_FORM', 'step_order' => 2, 'label' => 'Application Form', 'description' => 'Complete and submit the multi-step admission application form.', 'icon' => 'FileText', 'is_required' => true],
            ['step_key' => 'ADMISSION_STATUS', 'step_order' => 3, 'label' => 'Admission Status', 'description' => 'Await and review the admission decision on the submitted application.', 'icon' => 'ClipboardCheck', 'is_required' => true],
            ['step_key' => 'ACCEPTANCE_FEE', 'step_order' => 4, 'label' => 'Acceptance Fee', 'description' => 'Pay the ₦30,000 acceptance fee to confirm the admission offer.', 'icon' => 'Wallet', 'is_required' => false],
            ['step_key' => 'TUITION_PAYMENT', 'step_order' => 5, 'label' => 'Tuition Payment', 'description' => 'Pay the ₦195,000 tuition fee (installments supported).', 'icon' => 'Banknote', 'is_required' => false],
            ['step_key' => 'COMPLETED', 'step_order' => 6, 'label' => 'Completed', 'description' => 'Admission process complete — the student record has been created.', 'icon' => 'CheckCircle', 'is_required' => true],
        ] as $step) {
            DB::table('admission_step_definitions')->updateOrInsert(
                ['group' => 'PROCESS', 'step_key' => $step['step_key']],
                [
                    'step_order' => $step['step_order'],
                    'label' => $step['label'],
                    'description' => $step['description'],
                    'icon' => $step['icon'],
                    'is_required' => $step['is_required'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('admission_step_definitions')->where('group', 'PROCESS')->delete();
        DB::table('admission_step_definitions')->where('group', 'FORM')->where('step_key', 'REVIEW')->delete();

        foreach (self::FORM_RENAMES as $oldKey => $newKey) {
            DB::table('admission_step_definitions')->where('group', 'FORM')->where('step_key', $newKey)->update([
                'step_key' => $oldKey,
                'is_required' => true,
                'icon' => null,
            ]);
        }
    }
};
