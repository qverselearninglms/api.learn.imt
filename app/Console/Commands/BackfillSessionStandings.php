<?php

namespace App\Console\Commands;

use App\Models\Academic\AcademicSession;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User\Student;
use Illuminate\Console\Command;

/**
 * Session promotion (A47) §2 — one-time backfill: an OPEN standing in the
 * currently active session of each major program, for every student with a
 * current_level_id and an active-type status. Idempotent, no history
 * reconstruction from grades.
 */
class BackfillSessionStandings extends Command
{
    protected $signature = 'progression:backfill-standings {--dry-run}';
    protected $description = 'Create an OPEN session standing in the active session for every eligible student (A47 §2)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $activeSessions = AcademicSession::query()->where('is_active', true)->get()->keyBy('major_program_id');
        if ($activeSessions->isEmpty()) {
            $this->warn('No active academic sessions found.');

            return self::SUCCESS;
        }

        $created = 0;
        $skipped = 0;

        Student::query()
            ->whereNotNull('current_level_id')
            ->whereIn('status', ['ACTIVE', 'DEFERRED', 'SUSPENDED', 'RUSTICATED'])
            ->with('program')
            ->chunkById(500, function ($students) use ($activeSessions, $dryRun, &$created, &$skipped) {
                foreach ($students as $student) {
                    $majorProgramId = $student->program?->major_program_id;
                    $session = $majorProgramId !== null ? $activeSessions->get($majorProgramId) : null;
                    if ($session === null) {
                        $skipped++;
                        continue;
                    }

                    $exists = StudentSessionStanding::query()->where('student_id', $student->id)->where('academic_session_id', $session->id)->exists();
                    if ($exists) {
                        $skipped++;
                        continue;
                    }

                    $isRegistered = StudentEnrollment::query()->where('student_id', $student->id)->whereHas('offering', fn ($q) => $q->where('academic_session_id', $session->id))->exists();

                    if (! $dryRun) {
                        StudentSessionStanding::query()->create([
                            'student_id' => $student->id,
                            'academic_session_id' => $session->id,
                            'program_id' => $student->program_id,
                            'level_id' => $student->current_level_id,
                            'registration_status' => $isRegistered ? 'REGISTERED' : 'NOT_REGISTERED',
                            'outcome' => 'PENDING',
                            'state' => 'OPEN',
                        ]);
                    }
                    $created++;
                }
            });

        $this->info(($dryRun ? '[dry-run] ' : '') . "Created {$created} standing(s), skipped {$skipped} (already had one, or no active session for their major program).");

        return self::SUCCESS;
    }
}
