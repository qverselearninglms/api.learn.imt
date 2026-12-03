<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-10-28: with one active session per major program (production: two
 * "2026/2027" sessions, for major programs 1 and 2), program choices were
 * filed under "the first active session" whatever the applicant's major
 * program. Each choice filed under another major program's session is moved
 * to its own major program's active session, with the applicant's stage
 * progress, so ApplicantSessionResolver finds everything in one place.
 *
 * A choice is only moved when its session belongs to a DIFFERENT major
 * program and its own has an active session with no row for that applicant
 * yet. Re-running it changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $activeByMajor = DB::table('academic_sessions')->where('is_active', true)->whereNotNull('major_program_id')
            ->orderBy('id')->get(['id', 'major_program_id'])
            ->unique('major_program_id')->pluck('id', 'major_program_id');

        $choices = DB::table('admission_program_choices as c')
            ->join('academic_sessions as s', 's.id', '=', 'c.session_id')
            ->leftJoin('programs as p', 'p.id', '=', 'c.program_id')
            ->where('s.is_active', true)->whereNotNull('s.major_program_id')
            ->get(['c.id', 'c.user_id', 'c.session_id', 's.major_program_id as session_major', DB::raw('COALESCE(c.major_program_id, p.major_program_id) as own_major')]);

        foreach ($choices as $choice) {
            $target = $choice->own_major !== null ? ($activeByMajor[$choice->own_major] ?? null) : null;
            if ($target === null || (int) $choice->own_major === (int) $choice->session_major) {
                continue;
            }
            if (DB::table('admission_program_choices')->where('user_id', $choice->user_id)->where('session_id', $target)->exists()) {
                continue;
            }

            DB::transaction(function () use ($choice, $target) {
                DB::table('admission_program_choices')->where('id', $choice->id)->update(['session_id' => $target]);

                $taken = DB::table('admission_stage_progress')->where('user_id', $choice->user_id)->where('session_id', $target)->pluck('stage_key');
                DB::table('admission_stage_progress')->where('user_id', $choice->user_id)->where('session_id', $choice->session_id)
                    ->whereNotIn('stage_key', $taken)->update(['session_id' => $target]);
            });
        }
    }

    public function down(): void
    {
        // Data repair only; the previous filing was the bug.
    }
};
