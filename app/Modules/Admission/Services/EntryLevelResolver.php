<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\Level;
use App\Models\Academic\Program;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\User\Student;
use Illuminate\Support\Facades\DB;

/**
 * The level a new student starts at (2026-11-28), the one rule every path
 * that makes a student uses:
 *
 *   UTME          the programme's entry level (100 when not set)
 *   DIRECT_ENTRY  the programme's direct entry level (200 by default)
 *   TRANSFER      the level the admin chose when approving
 *
 * A level an admin set on the choice when approving always wins.
 */
class EntryLevelResolver
{
    public const NEEDS_VERIFICATION = ['DIRECT_ENTRY', 'TRANSFER'];

    public function forChoice(?AdmissionProgramChoice $choice): ?int
    {
        if ($choice === null) {
            return $this->levelId(100);
        }
        if ($choice->entry_level_id !== null) {
            return (int) $choice->entry_level_id;
        }
        $program = $choice->program_id !== null ? Program::query()->find($choice->program_id) : null;
        if (! self::usesLevels($program)) {
            return null;
        }

        return match ($choice->entry_mode) {
            'DIRECT_ENTRY' => $this->directEntryLevelId($program),
            default => $this->baseLevelId($program),
        };
    }

    /**
     * Certificate and foundational programmes, and session-only major
     * programmes, have no per-student level (their students keep none).
     */
    public static function usesLevels(?Program $program): bool
    {
        if ($program === null) {
            return true;
        }
        if (in_array($program->program_category, ['CERTIFICATE', 'FOUNDATIONAL'], true)) {
            return false;
        }

        return ! (bool) $program->majorProgram?->isSessionOnly();
    }

    /** UTME entry level: the programme's own, else 100. */
    public function baseLevelId(?Program $program): ?int
    {
        return $program?->entry_level_id !== null ? (int) $program->entry_level_id : $this->levelId(100);
    }

    /**
     * Direct entry level: the programme's own, else 200. A programme with
     * none set takes no direct entry (refused when the choice is made), so
     * the 200 fallback only covers choices made before it was cleared.
     */
    public function directEntryLevelId(?Program $program): ?int
    {
        return $program?->direct_entry_level_id !== null ? (int) $program->direct_entry_level_id : $this->levelId(200);
    }

    /** The level a student started at: recorded, else their programme's UTME entry level. */
    public function studentEntryLevelId(Student $student): ?int
    {
        if ($student->entry_level_id !== null) {
            return (int) $student->entry_level_id;
        }

        return $this->baseLevelId($student->program);
    }

    /** Whether the choice needs an admin to check the qualification (direct entry, transfer). */
    public static function needsVerification(?AdmissionProgramChoice $choice): bool
    {
        return $choice !== null && in_array($choice->entry_mode, self::NEEDS_VERIFICATION, true);
    }

    private function levelId(int $numeric): ?int
    {
        $id = DB::table('levels')->where('numeric_value', $numeric)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * A direct entry student never starts below their programme's direct
     * entry level (2026-12-02): an offer made at Level 100 (one level picked
     * for a mixed batch, say) is raised to it. Anyone else keeps $levelId.
     */
    public function atLeastDirectEntry(?int $levelId, ?string $entryMode, ?Program $program): ?int
    {
        if ($levelId === null || strtoupper((string) $entryMode) !== 'DIRECT_ENTRY' || ! self::usesLevels($program)) {
            return $levelId;
        }
        $de = $this->directEntryLevelId($program);
        if ($de === null) {
            return $levelId;
        }

        return ($this->levelNumber($levelId) ?? 0) < ($this->levelNumber($de) ?? 0) ? $de : $levelId;
    }

    public function levelNumber(?int $levelId): ?int
    {
        return $levelId !== null ? Level::query()->whereKey($levelId)->value('numeric_value') : null;
    }
}
