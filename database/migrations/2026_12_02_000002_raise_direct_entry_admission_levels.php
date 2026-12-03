<?php

use App\Models\Academic\Program;
use App\Modules\Admission\Services\EntryLevelResolver;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Direct entry students whose admission (or entry level) was recorded below
 * their programme's direct entry level (2026-12-02): an offer made at
 * Level 100 for a direct entry applicant. Raises the admission's level and
 * the student's entry and current level to the direct entry level, so the
 * New Students' Courses check, carryovers and registration agree.
 */
return new class extends Migration
{
    public function up(): void
    {
        $resolver = app(EntryLevelResolver::class);

        DB::table('students')->where('entry_mode', 'DIRECT_ENTRY')->orderBy('id')->get()->each(function (object $s) use ($resolver) {
            $program = Program::query()->find($s->program_id);
            $raise = fn ($levelId) => $resolver->atLeastDirectEntry($levelId !== null ? (int) $levelId : null, 'DIRECT_ENTRY', $program);

            if ($s->admission_id !== null) {
                $admissionLevel = DB::table('admissions')->where('id', $s->admission_id)->value('level_id');
                if ($admissionLevel !== null && (int) $raise($admissionLevel) !== (int) $admissionLevel) {
                    DB::table('admissions')->where('id', $s->admission_id)->update(['level_id' => $raise($admissionLevel), 'updated_at' => now()]);
                }
            }
            $update = [];
            foreach (['entry_level_id', 'current_level_id'] as $col) {
                if ($s->{$col} !== null && (int) $raise($s->{$col}) !== (int) $s->{$col}) {
                    $update[$col] = $raise($s->{$col});
                }
            }
            if ($update !== []) {
                DB::table('students')->where('id', $s->id)->update($update + ['updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // Data correction; nothing to undo safely.
    }
};
