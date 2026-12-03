<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the existing fixed 8-step shape as day-one AdmissionStepDefinition
 * rows, verbatim from admission_README.md's "Form Steps Overview" table —
 * so the registry starts in sync with what the application form already
 * does today, and an admin edits/reorders from there rather than starting
 * from an empty list that doesn't match reality.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach ([
            ['step_key' => 'personal_information', 'step_order' => 1, 'label' => 'Personal Information', 'description' => 'LGA, religion, date of birth, gender, hometown, addresses, disability.'],
            ['step_key' => 'sponsor_information', 'step_order' => 2, 'label' => 'Sponsor Information', 'description' => 'Conditional sponsor details, shown only when the applicant indicates they have a sponsor.'],
            ['step_key' => 'next_of_kin', 'step_order' => 3, 'label' => 'Next of Kin', 'description' => 'Name, relationship, phone, address, email, occupation.'],
            ['step_key' => 'documents', 'step_order' => 4, 'label' => 'Documents', 'description' => 'Passport photo, first school leaving certificate, O-level result, other supporting documents.'],
            ['step_key' => 'qualification_fields', 'step_order' => 5, 'label' => 'Qualification Fields', 'description' => 'Combined result type, awaiting-result flag.'],
            ['step_key' => 'exam_sitting', 'step_order' => 6, 'label' => 'Exam Sitting', 'description' => 'First/second sitting exam type, year, exam number.'],
            ['step_key' => 'qualification_documents', 'step_order' => 7, 'label' => 'Qualification Documents', 'description' => 'First and second sitting result documents.'],
            ['step_key' => 'program_selection', 'step_order' => 8, 'label' => 'Program Selection', 'description' => 'Start term, study mode, agreement to terms.'],
        ] as $step) {
            DB::table('admission_step_definitions')->updateOrInsert(
                ['step_key' => $step['step_key']],
                [
                    'step_order' => $step['step_order'],
                    'label' => $step['label'],
                    'description' => $step['description'],
                    'is_required' => true,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('admission_step_definitions')->whereIn('step_key', [
            'personal_information', 'sponsor_information', 'next_of_kin', 'documents',
            'qualification_fields', 'exam_sitting', 'qualification_documents', 'program_selection',
        ])->delete();
    }
};
