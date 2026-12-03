<?php

namespace App\Modules\Academic\Services;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Semester;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Admission\Services\ApplicantSessionResolver;
use Illuminate\Support\Facades\DB;

/**
 * The active session and semester that apply to someone (2026-10-29).
 *
 * Each major program runs its own sessions one after another, and two major
 * programs can each have a session active at the same time (production: two
 * "2026/2027" sessions). "The first active session/semester" therefore
 * picked an arbitrary major program's term for fees, the calendar,
 * timetables, Moodle imports and admissions. Every one of those now asks
 * here, with the major program that applies:
 *
 *  - a student: their program's major program;
 *  - an applicant: the session their admission is filed under
 *    (ApplicantSessionResolver);
 *  - staff scoped to exactly one major program: that one;
 *  - anyone else: the institution-wide session, or the only active one.
 */
class ActiveTermResolver
{
    public function __construct(private readonly ApplicantSessionResolver $applicants)
    {
    }

    public function sessionForMajorProgram(?int $majorProgramId): ?AcademicSession
    {
        return AcademicSession::activeFor($majorProgramId);
    }

    /** $majorProgramId: an explicit choice (e.g. ?majorProgramId=) wins over the user's own. */
    public function sessionForUser(User $user, ?int $majorProgramId = null): ?AcademicSession
    {
        if ($majorProgramId !== null) {
            return AcademicSession::activeFor($majorProgramId);
        }

        $student = Student::query()->with('program')->where('user_id', $user->id)->first();
        if ($student !== null) {
            return $this->studentTerm($student)['session'];
        }

        $staffMajorProgramId = $this->singleScopedMajorProgramId($user);
        if ($staffMajorProgramId !== null) {
            return AcademicSession::activeFor($staffMajorProgramId);
        }

        return $this->applicants->sessionFor($user->id);
    }

    public function semesterForUser(User $user, ?int $majorProgramId = null): ?Semester
    {
        if ($majorProgramId === null) {
            $student = Student::query()->with('program')->where('user_id', $user->id)->first();
            if ($student !== null) {
                return $this->studentTerm($student)['semester'];
            }
        }

        return $this->activeSemesterOf($this->sessionForUser($user, $majorProgramId));
    }

    /**
     * A student's session and semester (2026-11-24). A new student starts in
     * the session they were admitted into (admissions.session_id), in its
     * FIRST semester, not in whatever term their major program is running:
     * the admission cycle for 2026/2027 can be open while 2025/2026 is
     * still active and in its second semester, and new students were being
     * shown 100-level second-semester courses.
     *
     *  - admission session not started yet (it starts after the active
     *    session): that session, first semester;
     *  - admission session is the active one, but the student has not
     *    registered for any course in it yet (late admission or payment):
     *    first semester as well;
     *  - otherwise (registered, or an older session): the active session
     *    and semester, like every other student.
     *
     * @return array{session: ?AcademicSession, semester: ?Semester}
     */
    public function studentTerm(Student $student): array
    {
        $active = AcademicSession::activeFor($this->int($student->program?->major_program_id));
        $entry = $this->entrySession($student);

        if ($entry !== null) {
            $notStarted = $active === null || ($entry->id !== $active->id && $entry->start_date > $active->start_date);
            $startingNow = $active !== null && $entry->id === $active->id && ! $this->hasRegisteredIn($student, $entry);
            if ($notStarted || $startingNow) {
                return ['session' => $entry, 'semester' => $this->firstSemesterOf($entry)];
            }
        }

        return ['session' => $active, 'semester' => $this->activeSemesterOf($active)];
    }

    /** The session the student was admitted into, if known (entrySessionSource() says from where). */
    public function entrySession(Student $student): ?AcademicSession
    {
        $sessionId = $this->entrySessionSource($student)['sessionId'];

        return $sessionId !== null ? AcademicSession::query()->find($sessionId) : null;
    }

    /**
     * Where the admission session comes from (2026-11-25), first match wins:
     * OVERRIDE an admin's correction (students.entry_session_id); ADMISSION
     * the linked admission record; APPLICATION the admission made from the
     * student's own application when none is linked (a missing link).
     *
     * @return array{sessionId: int|null, source: 'OVERRIDE'|'ADMISSION'|'APPLICATION'|null, admissionId: int|null}
     */
    public function entrySessionSource(Student $student): array
    {
        $override = $student->getAttribute('entry_session_id');
        if ($override !== null) {
            return ['sessionId' => (int) $override, 'source' => 'OVERRIDE', 'admissionId' => $this->admissionIdFor($student)];
        }

        $admissionId = $this->admissionIdFor($student);
        $sessionId = $admissionId !== null ? DB::table('admissions')->where('id', $admissionId)->value('session_id') : null;

        return [
            'sessionId' => $sessionId !== null ? (int) $sessionId : null,
            'source' => $sessionId === null ? null : ($student->admission_id !== null ? 'ADMISSION' : 'APPLICATION'),
            'admissionId' => $admissionId,
        ];
    }

    /** The linked admission, or else the newest one made from the student's own application. */
    public function admissionIdFor(Student $student): ?int
    {
        if ($student->admission_id !== null) {
            return (int) $student->admission_id;
        }
        $id = DB::table('admissions as a')->join('admission_applications as ap', 'ap.id', '=', 'a.application_id')
            ->where('ap.user_id', $student->user_id)->orderByDesc('a.admission_date')->orderByDesc('a.id')->value('a.id');

        return $id !== null ? (int) $id : null;
    }

    public function firstSemesterOf(AcademicSession $session): ?Semester
    {
        return Semester::query()->where('academic_session_id', $session->id)->orderBy('start_date')->orderBy('id')->first();
    }

    private function hasRegisteredIn(Student $student, AcademicSession $session): bool
    {
        return StudentEnrollment::query()
            ->where('student_id', $student->id)
            ->whereNotIn('status', ['DROPPED', 'WITHDRAWN'])
            ->whereIn('semester_id', Semester::query()->where('academic_session_id', $session->id)->select('id'))
            ->exists();
    }

    public function semesterForMajorProgram(?int $majorProgramId): ?Semester
    {
        return $this->activeSemesterOf(AcademicSession::activeFor($majorProgramId));
    }

    public function activeSemesterOf(?AcademicSession $session): ?Semester
    {
        return $session === null ? null
            : Semester::query()->where('academic_session_id', $session->id)->where('is_active', true)->first();
    }

    /** Every active session's id — "is this in a current term?" for any major program. */
    public function activeSessionIds(): array
    {
        return AcademicSession::query()->where('is_active', true)->pluck('id')->all();
    }

    private function singleScopedMajorProgramId(User $user): ?int
    {
        $scope = $user->majorProgramScope();

        return is_array($scope) && count($scope) === 1 ? $this->int($scope[0]['id'] ?? null) : null;
    }

    private function int(mixed $value): ?int
    {
        return $value !== null ? (int) $value : null;
    }
}
