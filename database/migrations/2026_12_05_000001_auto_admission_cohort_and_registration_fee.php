<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-05 (Digital Orientation):
 * - admission_applications.cohort_id: the cohort an applicant picks on the
 *   form (the `cohortId` system field). A programme admitted without a
 *   decision step puts the new student straight into it.
 * - fee_types.category REGISTRATION: a fee paid to register courses; paying
 *   it registers the student's compulsory courses for the term.
 */
return new class extends Migration
{
    private const CATEGORIES = ['APPLICATION', 'ACCEPTANCE', 'TUITION', 'HOSTEL', 'CLEARANCE', 'OTHER'];

    public function up(): void
    {
        if (! Schema::hasColumn('admission_applications', 'cohort_id')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->unsignedInteger('cohort_id')->nullable();
                $table->foreign('cohort_id')->references('id')->on('cohorts')->nullOnDelete();
            });
        }

        $this->setCategories([...self::CATEGORIES, 'REGISTRATION']);
    }

    public function down(): void
    {
        DB::table('fee_types')->where('category', 'REGISTRATION')->update(['category' => 'OTHER']);
        $this->setCategories(self::CATEGORIES);

        if (Schema::hasColumn('admission_applications', 'cohort_id')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                $table->dropForeign(['cohort_id']);
                $table->dropColumn('cohort_id');
            });
        }
    }

    /** @param list<string> $categories */
    private function setCategories(array $categories): void
    {
        $list = implode(',', array_map(fn (string $c) => "'{$c}'", $categories));
        DB::statement("ALTER TABLE fee_types MODIFY category ENUM({$list}) NOT NULL DEFAULT 'OTHER'");
    }
};
