<?php

use App\Modules\Admission\Services\StandardAdmissionForm;
use Illuminate\Database\Migrations\Migration;

/**
 * Repairs application forms emptied by an instance reset (2026-11-19).
 * ESUT showed "No questions yet" on Personal Information where Polynek
 * lists nationality, state, LGA... An instance reset cleared every form
 * question and never put any back, and it re-created the FORM steps under
 * their old lowercase keys (personal_information...).
 *
 * - FORM steps under an old key are renamed to the current one
 *   (PERSONAL_INFO...), in every scope.
 * - Every standard FORM step with no questions at all gets the standard
 *   questions (StandardAdmissionForm, the same set Polynek has).
 *
 * A step that already has questions is not changed, so anything an admin
 * set up is kept. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        StandardAdmissionForm::normaliseLegacyStepKeys();
        StandardAdmissionForm::fillEmptySteps();
    }

    /** No-op: questions added here may since have been edited by an admin. */
    public function down(): void
    {
    }
};
