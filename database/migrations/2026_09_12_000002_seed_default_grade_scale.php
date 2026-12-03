<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * grade_scales (grading_scheme_id = NULL — the pre-Multi-Structure-Restructure
 * default scale) has had a table since 2026_04_15_000003 but was never
 * actually seeded with rows. Every submitted score needs a matching band to
 * resolve a letter grade / GPA point (GradingEngineService::computeScore());
 * with zero rows here, no score in the default (non-WAEC) grading path can
 * ever be classified.
 *
 * Standard Nigerian university 5-point GPA scale (A=5.0 down to F=0.0).
 * This is a placeholder to unblock a fresh install, not a substitute for
 * the registrar confirming this institution's real grade bands/cutoffs
 * before any real result is published — see grade-scale-starter.json's own
 * confidence note.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach ([
            ['grade' => 'A', 'min' => 70.00, 'max' => 100.00, 'point' => 5.00, 'description' => 'Excellent'],
            ['grade' => 'B', 'min' => 60.00, 'max' => 69.99, 'point' => 4.00, 'description' => 'Very Good'],
            ['grade' => 'C', 'min' => 50.00, 'max' => 59.99, 'point' => 3.00, 'description' => 'Good'],
            ['grade' => 'D', 'min' => 45.00, 'max' => 49.99, 'point' => 2.00, 'description' => 'Pass'],
            ['grade' => 'E', 'min' => 40.00, 'max' => 44.99, 'point' => 1.00, 'description' => 'Weak Pass'],
            ['grade' => 'F', 'min' => 0.00, 'max' => 39.99, 'point' => 0.00, 'description' => 'Fail'],
        ] as $scale) {
            DB::table('grade_scales')->updateOrInsert(
                ['grading_scheme_id' => null, 'grade' => $scale['grade']],
                [
                    'min_score' => $scale['min'],
                    'max_score' => $scale['max'],
                    'grade_point' => $scale['point'],
                    'description' => $scale['description'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        DB::table('grade_scales')->whereNull('grading_scheme_id')->whereIn('grade', ['A', 'B', 'C', 'D', 'E', 'F'])->delete();
    }
};
