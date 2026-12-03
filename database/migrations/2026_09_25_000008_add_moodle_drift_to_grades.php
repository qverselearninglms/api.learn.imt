<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deviation from C5 (recorded in the .bru docs): a row past DRAFT keeps its
 * raw scores on re-pull and gets the MOODLE_DRIFT flag; the new Moodle
 * values it would have taken are "visible" (C4), so they need a home.
 * Shape: {"rawCa": number|null, "rawExam": number|null, "detectedAt": iso}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->json('moodle_drift')->nullable()->after('flags');
        });
    }

    public function down(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->dropColumn('moodle_drift');
        });
    }
};
