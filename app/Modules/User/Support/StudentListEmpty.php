<?php

namespace App\Modules\User\Support;

use App\Models\User;
use App\Models\User\Student;
use Illuminate\Support\Facades\DB;

/**
 * Why the unfiltered student list came back empty, and how to fix it
 * (2026-11-12: an admin saw no students although the users table had
 * student accounts).
 *
 * The list reads the `students` table (one row per student: matric number,
 * programme, level), not `users`. A user with the student role but no
 * students row never shows here.
 */
final class StudentListEmpty
{
    /**
     * @param  list<int>|null  $majorProgramScopeIds  null = unrestricted
     * @param  list<int>|null  $programScopeIds  tutor/hod/dean programmes, null = not used
     * @param  int|null  $selectedMajorProgramId  the major programme tab the caller picked
     * @return array{reasonCode: string, reason: string, fix: string, fixLink: ?string, fixLabel: ?string}
     */
    public static function explain(?array $majorProgramScopeIds, ?array $programScopeIds, ?int $selectedMajorProgramId = null): array
    {
        $students = Student::query()->count();
        $studentUsers = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'student'))->count();

        if ($students === 0) {
            return self::describe($students, $studentUsers, null, null, 0);
        }

        if ($selectedMajorProgramId !== null) {
            $tab = (string) DB::table('major_programs')->where('id', $selectedMajorProgramId)->value('name');

            return self::filtered($students, $tab);
        }

        // No programme, or a programme with no major programme: hidden from
        // every admin limited to major programmes.
        $noProgramme = Student::query()->where(fn ($q) => $q->whereNull('program_id')
            ->orWhereHas('program', fn ($p) => $p->whereNull('major_program_id')))->count();
        $scopeNames = null;
        if ($majorProgramScopeIds !== null) {
            $scopeNames = DB::table('major_programs')->whereIn('id', $majorProgramScopeIds ?: [0])->pluck('name')->all();
        } elseif ($programScopeIds !== null) {
            $scopeNames = DB::table('programs')->whereIn('id', $programScopeIds ?: [0])->pluck('name')->all();
        }

        return self::describe($students, $studentUsers, $scopeNames, $programScopeIds !== null ? 'programme' : 'major programme', $noProgramme);
    }

    /**
     * @param  list<string>|null  $scopeNames  what the caller is limited to (null = unrestricted)
     * @return array{reasonCode: string, reason: string, fix: string, fixLink: ?string, fixLabel: ?string}
     */
    public static function describe(int $students, int $studentUsers, ?array $scopeNames, ?string $scopeKind, int $withoutProgramme): array
    {
        if ($students === 0 && $studentUsers > 0) {
            return [
                'reasonCode' => 'NO_STUDENT_RECORDS',
                'reason' => "$studentUsers user account(s) have the student role, but there are no student records. This list reads the students table (matric number, programme, level), not the users table, so those accounts do not show here.",
                'fix' => 'For students from the old portal: run the Legacy Migration "Students" step as a live run (not a dry run); it creates their student records. For new applicants: promote them once admitted.',
                'fixLink' => '/admin/configurations/legacy-migration',
                'fixLabel' => 'Open Legacy Migration',
            ];
        }

        if ($students === 0) {
            return [
                'reasonCode' => 'NO_STUDENTS',
                'reason' => 'There are no students yet: no student records and no user has the student role.',
                'fix' => 'Import students from the old portal with the Legacy Migration "Students" step (live run), or promote admitted applicants.',
                'fixLink' => '/admin/configurations/legacy-migration',
                'fixLabel' => 'Open Legacy Migration',
            ];
        }

        if ($scopeNames !== null) {
            $limitedTo = $scopeNames === [] ? "no $scopeKind" : implode(', ', $scopeNames);

            return [
                'reasonCode' => 'OUT_OF_SCOPE',
                'reason' => "$students student record(s) exist, but your account only sees students in: $limitedTo."
                    .($withoutProgramme > 0 ? " $withoutProgramme of them have no programme, or a programme with no major programme, so no admin limited to major programmes can see them." : ''),
                'fix' => $scopeKind === 'programme'
                    ? 'You see only students in programmes you teach or head. Ask an admin to assign you to the right courses or department.'
                    : 'Ask a super admin to give your account access to the other major programmes (or remove the major-program limit on your role), in Users.'
                        .($withoutProgramme > 0 ? ' Then give every programme a major programme: php artisan qhub:admin --assign-programmes=CODE on the server (or set it on each programme in Course Structure).' : ''),
                'fixLink' => '/admin/users/summary',
                'fixLabel' => 'Open Users',
            ];
        }

        return self::filtered($students, null);
    }

    /** @return array{reasonCode: string, reason: string, fix: string, fixLink: ?string, fixLabel: ?string} */
    public static function filtered(int $students, ?string $tab): array
    {
        return [
            'reasonCode' => 'FILTERED_OUT',
            'reason' => "$students student record(s) exist, but none are in the selected major programme".($tab ? " ($tab)" : '').'.',
            'fix' => 'Choose "All" in the major programme tabs, or give these students a programme under this major programme.',
            'fixLink' => null,
            'fixLabel' => null,
        ];
    }
}
