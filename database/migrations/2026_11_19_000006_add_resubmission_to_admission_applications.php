<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A denied applicant may correct and resubmit their application
 * (2026-11-19). The same application (and number) is reused; each earlier
 * submission is kept here with its denial reason and documents, so the
 * admins see the whole history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('admission_applications', 'resubmission_count')) {
                $table->unsignedSmallInteger('resubmission_count')->default(0);
            }
            if (! Schema::hasColumn('admission_applications', 'previous_submissions')) {
                $table->json('previous_submissions')->nullable();
            }
            if (! Schema::hasColumn('admission_applications', 'resubmitted_at')) {
                $table->dateTime('resubmitted_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('admission_applications', function (Blueprint $table) {
            $table->dropColumn(['resubmission_count', 'previous_submissions', 'resubmitted_at']);
        });
    }
};
