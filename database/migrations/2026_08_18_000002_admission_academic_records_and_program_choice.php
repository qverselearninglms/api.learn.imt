<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Frontend Contract Changes spec (admission_README.md addendum) §1: the legacy
 * single previous_school/previous_qualification/qualifications fields don't
 * support more than one prior qualification and must be migrated into the
 * application_academic_records table (already created by the prior migration)
 * before being dropped. §1's ApplicantProgramChoice also carries a
 * second_choice_program_id the schema never had — added here as a nullable
 * FK, no data migration needed (nothing populated a "second choice" before).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('admission_applications', 'second_choice_program_id')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->unsignedInteger('second_choice_program_id')->nullable()->after('program_id');
                $table->foreign('second_choice_program_id')->references('id')->on('programs');
            });
        }

        if (Schema::hasColumn('admission_applications', 'previous_school')) {
            DB::statement(<<<'SQL'
                INSERT INTO application_academic_records
                    (application_id, institution, qualification, year_obtained, grade, created_at, updated_at)
                SELECT id, previous_school, COALESCE(NULLIF(previous_qualification, ''), 'Unspecified'), '', '', NOW(), NOW()
                FROM admission_applications
                WHERE previous_school IS NOT NULL AND previous_school != ''
            SQL);

            Schema::table('admission_applications', function (Blueprint $table) {
                $table->dropColumn(['previous_school', 'previous_qualification', 'qualifications']);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('admission_applications', 'previous_school')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->string('previous_school', 200)->nullable();
                $table->string('previous_qualification', 100)->nullable();
                $table->text('qualifications')->nullable();
            });
        }

        if (Schema::hasColumn('admission_applications', 'second_choice_program_id')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->dropForeign(['second_choice_program_id']);
                $table->dropColumn('second_choice_program_id');
            });
        }
    }
};
