<?php

namespace App\Modules\Progression\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User\Student;
use App\Modules\Academic\Services\ActiveTermResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Students with no record in the session they're moving on from
 * (2026-11-28). A session standing (one student, one session: level,
 * registration, outcome) is what moving on and the promotion run work from,
 * but standings were only created once (progression:backfill-standings) and
 * by promotion runs, so every student admitted or migrated since had none
 * and "Move on" silently moved nobody.
 *
 * This finds them and gives them their record in the source session, at
 * their level there. Students admitted into the target session (new
 * entrants) and students with no level are left alone.
 */
class SourceStandingService
{
    public const ELIGIBLE_STATUSES = ['ACTIVE', 'DEFERRED', 'SUSPENDED', 'RUSTICATED'];

    public function __construct(private readonly ActiveTermResolver $terms) {}

    /** Students of the major programme who'd move on from $source but have no record there. */
    public function missing(AcademicSession $source, AcademicSession $target, ?int $majorProgramId): Collection
    {
        return $this->query($source, $majorProgramId)->with('program.majorProgram')->get()
            ->reject(fn (Student $s) => (bool) $s->program?->majorProgram?->isSessionOnly())
            ->reject(fn (Student $s) => $this->isNewEntrantTo($s, $source, $target))
            ->values();
    }

    public function countMissing(AcademicSession $source, AcademicSession $target, ?int $majorProgramId): int
    {
        return $this->missing($source, $target, $majorProgramId)->count();
    }

    /**
     * Creates the missing source records. $levelFor(Student) gives the level
     * in the source session (default: their current level).
     *
     * @return int records created
     */
    public function create(AcademicSession $source, AcademicSession $target, ?int $majorProgramId, ?callable $levelFor = null): int
    {
        $created = 0;
        foreach ($this->missing($source, $target, $majorProgramId) as $student) {
            $levelId = $levelFor !== null ? $levelFor($student) : $student->current_level_id;
            if ($levelId === null) {
                continue;
            }
            $registered = StudentEnrollment::query()->where('student_id', $student->id)
                ->whereHas('offering', fn ($q) => $q->where('academic_session_id', $source->id))->exists();
            StudentSessionStanding::query()->create([
                'student_id' => $student->id,
                'academic_session_id' => $source->id,
                'program_id' => $student->program_id,
                'level_id' => (int) $levelId,
                'registration_status' => $registered ? 'REGISTERED' : 'NOT_REGISTERED',
                'outcome' => 'PENDING',
                'state' => 'OPEN',
            ]);
            $created++;
        }

        return $created;
    }

    /** Admitted into the target session (or later): a new entrant there, not someone moving on. */
    public function isNewEntrantTo(Student $student, AcademicSession $source, AcademicSession $target): bool
    {
        $entry = $this->terms->entrySession($student);
        if ($entry === null) {
            return false;
        }

        return $entry->id === $target->id || ($entry->id !== $source->id && $entry->start_date > $source->start_date);
    }

    private function query(AcademicSession $source, ?int $majorProgramId): Builder
    {
        return Student::query()
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->whereNotNull('current_level_id')
            ->when($majorProgramId !== null, fn ($q) => $q->whereHas('program', fn ($p) => $p->where('major_program_id', $majorProgramId)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('student_session_standings as ss')
                ->whereColumn('ss.student_id', 'students.id')->where('ss.academic_session_id', $source->id));
    }
}
