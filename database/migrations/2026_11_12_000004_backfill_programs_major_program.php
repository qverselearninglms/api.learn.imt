<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Programmes with no major programme are invisible to every admin who is
 * limited to major programmes: the student list keeps only students whose
 * programme's major_program_id is in the admin's grants (found 2026-11-12:
 * an admin granted the only major programme saw no students). Programmes
 * created before major programmes existed, or reused by the legacy import,
 * had none.
 *
 * With exactly one major programme there is only one right answer, so it is
 * filled in. With several, nothing is guessed: `php artisan qhub:admin
 * --assign-programmes=CODE` does it by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        $majors = DB::table('major_programs')->pluck('id');
        $orphans = DB::table('programs')->whereNull('major_program_id')->count();
        if ($orphans === 0) {
            return;
        }
        if ($majors->count() !== 1) {
            Log::warning("Programmes without a major programme: $orphans. Not filled in automatically because there are {$majors->count()} major programmes; run php artisan qhub:admin --assign-programmes=CODE.");

            return;
        }
        DB::table('programs')->whereNull('major_program_id')->update(['major_program_id' => $majors->first()]);
    }

    public function down(): void
    {
        // Not reversible: which rows were empty before is not recorded.
    }
};
