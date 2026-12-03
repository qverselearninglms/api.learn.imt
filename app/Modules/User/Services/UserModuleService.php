<?php

namespace App\Modules\User\Services;

use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Admission\Admission;
use App\Models\Audit\AuditLog;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Models\User\Staff;
use App\Models\User\Student;
use App\Modules\Auth\Services\AuthTokenService;
use App\Modules\Notification\Support\WelcomeEmailTemplate;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Business logic behind the User module's controllers: listing/reading/
 * updating/deactivating raw user accounts, plus full CRUD for the three
 * profile types (Student, Lecturer, Staff) that sit on top of a `User` row.
 * Creating a Lecturer or Staff profile also assigns the matching RBAC role
 * (`assignRole()`) so the account immediately gets that role's access.
 * Every mutating method writes an audit log entry with before/after state.
 */
class UserModuleService
{
    /** Role name aliases accepted in a bulk-import file's `role` column. */
    private const ROLE_ALIASES = ['lecturer' => 'tutor'];

    public function __construct(
        private readonly StudentCreationService $studentCreation,
        private readonly NotificationService $notification,
        private readonly AuthTokenService $tokens,
        private readonly MoodleSyncService $moodleSync,
    ) {
    }

    /** Paginated user list, filterable by free-text search and active status. */
    public function listUsers(array $filters): LengthAwarePaginator
    {
        $query = User::query()
            ->with(['roles', 'student', 'lecturer', 'staff'])
            ->when(($filters['search'] ?? null) !== null, fn(Builder $builder) => $builder->search($filters['search']))
            ->when(array_key_exists('isActive', $filters), fn(Builder $builder) => $builder->where('is_active', (bool) $filters['isActive']))
            ->when(($filters['role'] ?? null) !== null, fn(Builder $builder) => $builder->whereHas('roles', fn(Builder $r) => $r->where('name', $filters['role'])))
            // Absent = every account, deleted ones included (the old behaviour).
            ->when(($filters['deleted'] ?? null) === 'without', fn(Builder $builder) => $builder->whereNull('deleted_at'))
            ->when(($filters['deleted'] ?? null) === 'only', fn(Builder $builder) => $builder->whereNotNull('deleted_at'))
            ->orderByDesc('id');

        return $this->paginate($query, $filters);
    }

    /**
     * Aggregate counts for an admin dashboard widget — GET /users/stats.
     * No frontend contract exists for this endpoint (it 404'd until now);
     * shaped to match what an admin "users overview" card needs: totals,
     * the active/verified split, this-month growth, and a per-role
     * breakdown driven by whatever roles actually exist rather than a
     * hardcoded list.
     *
     * Extended for the Director module's Overview/Statistical tabs
     * (backend handoff §2.8) with byFaculty/studentsByLevel/
     * studentsByGender/tutorsByDesignation — real aggregates, not
     * client-side paging over the full table.
     *
     * @return array{totalUsers: int, activeUsers: int, inactiveUsers: int, verifiedUsers: int, newThisMonth: int, byRole: array<string, int>, byFaculty: array, studentsByLevel: array, studentsByGender: array, tutorsByDesignation: array}
     */
    public function getStats(): array
    {
        $byRole = Role::query()
            ->withCount('users')
            ->get()
            ->mapWithKeys(fn(Role $role) => [$role->name => $role->users_count])
            ->all();

        return [
            'totalUsers' => User::query()->count(),
            // BACKEND_WORK_STILL_NEEDED (2026-09-14) B6 — byRole can't stand
            // in for these: there's no fixed "tutor"/"student"/"staff" role
            // name (Lecturer/Student/Staff are their own tables, and a role
            // like "director" or "dean" is neither), so dashboards reading
            // byRole for a tutor/student/staff total saw 0. Count the actual
            // tables instead.
            'totalStudents' => Student::query()->count(),
            'totalTutors' => Lecturer::query()->count(),
            'totalStaff' => Staff::query()->count(),
            'activeUsers' => User::query()->where('is_active', true)->count(),
            'inactiveUsers' => User::query()->where('is_active', false)->count(),
            'verifiedUsers' => User::query()->where('is_verified', true)->count(),
            'newThisMonth' => User::query()->where('created_at', '>=', now()->startOfMonth())->count(),
            'byRole' => $byRole,
            'byFaculty' => $this->statsByFaculty(),
            'studentsByLevel' => $this->studentsByLevel(),
            'studentsByGender' => $this->studentsByGender(),
            'tutorsByDesignation' => $this->tutorsByDesignation(),
        ];
    }

    /** Student + tutor headcounts grouped by faculty (two different join depths — Student via program->department, Lecturer via department directly). */
    private function statsByFaculty(): array
    {
        $studentRows = Student::query()
            ->join('programs', 'programs.id', '=', 'students.program_id')
            ->join('departments', 'departments.id', '=', 'programs.department_id')
            ->join('faculties', 'faculties.id', '=', 'departments.faculty_id')
            ->selectRaw('faculties.id as faculty_id, faculties.name as faculty_name, COUNT(*) as student_count')
            ->groupBy('faculties.id', 'faculties.name')
            ->get()
            ->keyBy('faculty_id');

        $tutorRows = Lecturer::query()
            ->join('departments', 'departments.id', '=', 'lecturers.department_id')
            ->join('faculties', 'faculties.id', '=', 'departments.faculty_id')
            ->selectRaw('faculties.id as faculty_id, COUNT(*) as tutor_count')
            ->groupBy('faculties.id')
            ->get()
            ->keyBy('faculty_id');

        $facultyIds = $studentRows->keys()->merge($tutorRows->keys())->unique();

        return $facultyIds->map(fn($facultyId) => [
            'facultyId' => (int) $facultyId,
            'facultyName' => $studentRows->get($facultyId)?->faculty_name ?? \App\Models\Academic\Faculty::query()->find($facultyId)?->name,
            'students' => (int) ($studentRows->get($facultyId)->student_count ?? 0),
            'tutors' => (int) ($tutorRows->get($facultyId)->tutor_count ?? 0),
        ])->values()->all();
    }

    private function studentsByLevel(): array
    {
        return Student::query()
            ->join('levels', 'levels.id', '=', 'students.current_level_id')
            ->selectRaw('levels.numeric_value as level, COUNT(*) as count')
            ->groupBy('levels.numeric_value')
            ->orderBy('levels.numeric_value')
            ->get()
            ->map(fn($row) => ['level' => (int) $row->level, 'count' => (int) $row->count])
            ->all();
    }

    private function studentsByGender(): array
    {
        $rows = Student::query()->selectRaw('gender, COUNT(*) as count')->groupBy('gender')->pluck('count', 'gender');

        return [
            'male' => (int) ($rows['MALE'] ?? 0),
            'female' => (int) ($rows['FEMALE'] ?? 0),
        ];
    }

    private function tutorsByDesignation(): array
    {
        return Lecturer::query()
            ->selectRaw('designation, COUNT(*) as count')
            ->whereNotNull('designation')
            ->groupBy('designation')
            ->get()
            ->map(fn($row) => ['designation' => $row->designation, 'count' => (int) $row->count])
            ->all();
    }

    /** One user with its roles and whichever profile (student/lecturer/staff) it has, eager-loaded. */
    public function getUser(User $user): User
    {
        return $user->loadMissing(['roles', 'student', 'lecturer', 'staff']);
    }

    /** Applies the mapped user-column changes and audit-logs the before/after diff. */
    public function updateUser(User $user, array $payload, User $actor, Request $request): User
    {
        $original = $user->fresh()->toArray();

        $user->fill($this->mapUserAttributes($payload));
        $user->save();

        /** @var User $freshUser */
        $freshUser = $user->fresh();
        $updated = $this->getUser($freshUser);
        $this->writeAuditLog($actor, 'UPDATE', 'User', $updated->id, $original, $updated->toArray(), $request);

        return $updated;
    }

    /**
     * DELETE /users/{id}'s actual behavior, redefined 2026-09-28 on direct
     * instruction: revoke login (email, username, password, every issued
     * token) so the account can never authenticate again and its email
     * becomes free for a genuinely new registration — but destroy nothing
     * else. Every other record this user has (grades, payments,
     * enrollments, roles, their name) stays exactly as it was; this user_id
     * is never touched by any cascade. Not a SoftDeletes-style hide-from-
     * every-query trick either — the row (and everything it's attached to)
     * remains fully visible and queryable everywhere except login. The
     * original email/username are preserved in this audit log entry's
     * `old_values`, so a real record of who this was is never lost.
     */
    public function deleteUserAccount(User $user, User $actor, Request $request): void
    {
        $original = $user->fresh()->toArray();

        $this->tokens->revokeAllForUser($user->id);

        $user->forceFill([
            'email' => "deleted_user_{$user->id}_" . Str::random(10) . '@deleted.local',
            'username' => "deleted_user_{$user->id}_" . Str::random(8),
            'password_hash' => null,
            'must_reset_password' => false,
            'is_active' => false,
            'deleted_at' => now(),
        ])->save();

        $this->writeAuditLog($actor, 'DELETE', 'User', $user->id, $original, $user->fresh()->toArray(), $request);
        Log::info('User account deleted (login revoked, records retained)', ['userId' => $user->id, 'actorId' => $actor->id]);
    }

    /** Paginated student list, filterable by search, status, program, and level. */
    public function listStudents(array $filters): LengthAwarePaginator
    {
        $query = Student::query()
            ->with(['user', 'program', 'currentLevel', 'currentCohort'])
            ->when(($filters['search'] ?? null) !== null, fn (Builder $builder) => $builder->search($filters['search']))
            ->when(($filters['status'] ?? null) !== null, fn (Builder $builder) => $builder->byStatus($filters['status']))
            ->when(($filters['programId'] ?? null) !== null, fn (Builder $builder) => $builder->byProgram($filters['programId']))
            ->when(($filters['currentLevelId'] ?? null) !== null, fn (Builder $builder) => $builder->byLevel($filters['currentLevelId']))
            ->when(($filters['level'] ?? null) !== null, fn (Builder $builder) => $builder->byLevelValue($filters['level']))
            ->when(($filters['facultyName'] ?? null) !== null, fn (Builder $builder) => $builder->byFacultyName($filters['facultyName']))
            ->when(($filters['departmentName'] ?? null) !== null, fn (Builder $builder) => $builder->byDepartmentName($filters['departmentName']))
            ->orderByDesc('id');

        // Major-Program Scoping enforcement (added 2026-09-14) — resolved
        // in the controller (ScopesByMajorProgram::resolveMajorProgramScopeIds(),
        // including the OUT_OF_SCOPE abort on a bad ?majorProgramId=) since
        // that needs the Request; null here means unrestricted, [] means
        // "this caller's scope is genuinely empty — return nothing."
        if (array_key_exists('majorProgramScopeIds', $filters) && $filters['majorProgramScopeIds'] !== null) {
            $ids = $filters['majorProgramScopeIds'];
            $query->whereHas('program', fn (Builder $q) => $q->whereIn('major_program_id', $ids));
        }

        // A49 §9 — tutor/hod/dean: limited to the programs they teach in or head, never a
        // major-program scope (they don't have one). An empty resolved scope means "return
        // nothing", not "unrestricted" — same discipline as the majorProgramScopeIds branch above.
        if (array_key_exists('programScopeIds', $filters)) {
            $query->whereIn('program_id', $filters['programScopeIds'] ?: [0]);
        }

        return $this->paginate($query, $filters);
    }

    /** One student with user/program/level eager-loaded. */
    public function getStudent(Student $student): Student
    {
        return $student->loadMissing(['user', 'program', 'currentLevel', 'currentCohort']);
    }

    /**
     * Admin escape hatch, added 2026-09-17 alongside the fix to the
     * automatic promotion path (as of 2026-09-22,
     * AdmissionStageProgressService::maybeCompleteAdmission(); was
     * PaymentService::onTuitionPaymentVerified() — StudentCreationService::
     * createStudentForUser()'s own docblock has the full story) — a
     * Certificate applicant who fully paid tuition before that fix shipped
     * stayed permanently stuck as "Applicant", since the promotion only
     * ever fires once, at the moment of payment verification, never
     * retroactively. Lets an admin manually trigger it for a specific
     * already-paid user without needing a second payment or DB access.
     * Same idempotency as the automatic path — 409s if already a student.
     */
    public function promoteApplicantToStudent(int $userId): Student
    {
        // Idempotent on the Student half specifically so this can be
        // re-run to backfill the Moodle half alone for someone this
        // endpoint already promoted before the fix below existed — a
        // second call no longer 409s outright, it just skips creation and
        // falls through to the (previously-skipped) Moodle sync.
        $student = Student::query()->where('user_id', $userId)->first()
            ?? $this->studentCreation->createStudentForUser($userId);

        // Bug fixed 2026-09-17, found live: the first batch of applicants
        // promoted through this endpoint got a real Student record but
        // hit "Student is not yet synced to Moodle" the moment they tried
        // to open a course — this method originally stopped at Student
        // creation, but the automatic promotion path (now
        // AdmissionStageProgressService::maybeCompleteAdmission()) always
        // follows it with MoodleSyncService::onTuitionVerified(), which
        // creates the Moodle account and enrolls them in every course
        // they're currently ENROLLED in. Never let a Moodle-side failure
        // take the Student record down with it — same reasoning as the
        // automatic path's own try/catch.
        try {
            $this->moodleSync->onTuitionVerified($userId);
        } catch (Throwable $e) {
            Log::warning('Moodle sync failed on manual student promotion', ['userId' => $userId, 'error' => $e->getMessage()]);
        }

        return $student->loadMissing(['user', 'program', 'currentLevel', 'currentCohort']);
    }

    /** Looks up a student by their exact matric number; 404s if none matches. */
    public function findStudentByMatricNumber(string $matricNumber): Student
    {
        /** @var Student $student */
        $student = Student::query()
            ->with(['user', 'program', 'currentLevel', 'currentCohort'])
            ->where('matric_number', $matricNumber)
            ->firstOrFail();

        return $student;
    }

    /** Updates a student's user-level fields and profile fields together, audit-logged. */
    public function updateStudent(Student $student, array $payload, User $actor, Request $request): Student
    {
        return DB::transaction(function () use ($student, $payload, $actor, $request) {
            $student = $student->loadMissing('user');
            $original = $student->fresh()->load('user')->toArray();

            $userAttributes = $this->mapUserAttributes($payload);
            if ($userAttributes !== []) {
                $student->user->fill($userAttributes);
                $student->user->save();
            }

            $student->fill($this->mapStudentAttributes($payload));
            // Change of programme: a cohort belongs to one programme, so a
            // cohort of the old programme no longer applies.
            if ($student->isDirty('program_id') && $student->current_cohort_id !== null
                && (int) DB::table('cohorts')->where('id', $student->current_cohort_id)->value('program_id') !== (int) $student->program_id) {
                $student->current_cohort_id = null;
            }
            $student->save();

            /** @var Student $freshStudent */
            $freshStudent = $student->fresh();
            $updated = $this->getStudent($freshStudent);
            $this->writeAuditLog($actor, 'UPDATE', 'Student', $updated->id, $original, $updated->toArray(), $request);

            return $updated;
        });
    }

    /** Paginated lecturer list, filterable by search (staff number/designation/user), department, and active status. */
    public function listLecturers(array $filters): LengthAwarePaginator
    {
        $query = Lecturer::query()
            ->with(['user.userRoles.majorProgram', 'department.faculty', 'courseAssignments.offering.course:id,code,title', 'courseAssignments.offering.semester.academicSession'])
            ->when(($filters['search'] ?? null) !== null, function (Builder $builder) use ($filters) {
                $search = trim((string) $filters['search']);

                if ($search === '') {
                    return;
                }

                $builder
                    ->where('staff_number', 'like', "%{$search}%")
                    ->orWhere('designation', 'like', "%{$search}%")
                    ->orWhereHas('user', fn(Builder $userQuery) => $userQuery->search($search));
            })
            ->when(($filters['departmentId'] ?? null) !== null, fn(Builder $builder) => $builder->where('department_id', $filters['departmentId']))
            ->when(($filters['facultyName'] ?? null) !== null, fn(Builder $builder) => $builder->byFacultyName($filters['facultyName']))
            ->when(($filters['departmentName'] ?? null) !== null, fn(Builder $builder) => $builder->byDepartmentName($filters['departmentName']))
            ->when(array_key_exists('isActive', $filters), fn(Builder $builder) => $builder->where('is_active', (bool) $filters['isActive']))
            ->when(array_key_exists('onboardingComplete', $filters), function (Builder $builder) use ($filters) {
                // tutor_onboarding_workflow.md  — surfaces stragglers for
                // the resend-invite fallback ("Pending first login" chip).
                if ((bool) $filters['onboardingComplete']) {
                    $builder
                        ->where('onboarding_progress->profileConfirmed', true)
                        ->where('onboarding_progress->coursesConfirmed', true)
                        ->where('onboarding_progress->firstAnnouncementPosted', true);
                } else {
                    $builder->where(function (Builder $incomplete) {
                        $incomplete->whereNull('onboarding_progress')
                            ->orWhere('onboarding_progress->profileConfirmed', false)
                            ->orWhere('onboarding_progress->coursesConfirmed', false)
                            ->orWhere('onboarding_progress->firstAnnouncementPosted', false);
                    });
                }
            })
            ->orderByDesc('id');

        // A13 — a lecturer has no Program of their own to scope through
        // (unlike students, who scope via student.program.major_program_id);
        // their major-program membership lives on their own role grants
        // (user_roles.major_program_id, Major-Program Scoping README.md
        // §4.C — e.g. a TUTOR role scoped to Degree, or to both Degree and
        // Part-Time as two separate grant rows). Matches a lecturer whose
        // user holds ANY role grant scoped to this major program.
        if (($filters['majorProgramId'] ?? null) !== null) {
            $majorProgramId = $filters['majorProgramId'];
            $query->whereHas('user.userRoles', fn (Builder $q) => $q->where('major_program_id', $majorProgramId));
        }

        return $this->paginate($query, $filters);
    }

    /** One lecturer with user/department eager-loaded. */
    public function getLecturer(Lecturer $lecturer): Lecturer
    {
        return $lecturer->loadMissing(['user.userRoles.majorProgram', 'department.faculty', 'courseAssignments.offering.course:id,code,title', 'courseAssignments.offering.semester.academicSession']);
    }

    /**
     * tutor_onboarding_workflow.md §5, tutor_onboarding_README.md §4 — NEW.
     * Idempotent: marking an already-true step just returns the current
     * state unchanged. Only ever sets a step true; there's no
     * "un-complete" action, matching the spec exactly.
     *
     * @return array{profileConfirmed: bool, coursesConfirmed: bool, firstAnnouncementPosted: bool}
     */
    public function updateOnboardingProgress(Lecturer $lecturer, string $step): array
    {
        $progress = $lecturer->onboarding_progress ?? Lecturer::defaultOnboardingProgress();

        if ($progress[$step] === true) {
            return $progress;
        }

        $progress[$step] = true;
        $lecturer->update(['onboarding_progress' => $progress]);

        return $progress;
    }

    /** Turns an existing user into a lecturer: creates the profile row and assigns the `tutor` role. */
    /**
     * Create-or-Attach, added 2026-09-23 (sandbox/create-or-attach/) —
     * `payload['email']` no longer has to match an existing User (the
     * request's own `exists:users,email` rule was dropped); when it
     * doesn't, findOrCreateUserForProfile() creates one inline instead of
     * 422ing "The selected email is invalid." with no actionable next
     * step. $emailOptions is only consulted when a new account was
     * actually created (see finishGeneratedPassword()).
     *
     * @param array{sendWelcomeEmail?: bool, loginUrl?: string, templateId?: int} $emailOptions
     * @return array{lecturer: Lecturer, userCreated: bool, generatedPassword?: string, emailSent?: bool, emailError?: string}
     */
    public function createLecturer(array $payload, User $actor, Request $request, array $emailOptions = []): array
    {
        return DB::transaction(function () use ($payload, $actor, $request, $emailOptions) {
            [$user, $userCreated, $generatedPassword] = $this->findOrCreateUserForProfile($payload, $actor);

            abort_if(
                Lecturer::query()->where('user_id', $user->id)->exists(),
                Response::HTTP_CONFLICT,
                'The selected user already has a lecturer profile.'
            );

            abort_if(
                Staff::query()->where('staff_number', $payload['staffNumber'])->exists(),
                Response::HTTP_CONFLICT,
                'The staff number is already assigned to a staff profile.'
            );

            $user->fill($this->mapUserAttributes($payload));
            $user->save();

            $lecturer = Lecturer::query()->create(array_merge(
                ['user_id' => $user->id, 'onboarding_progress' => Lecturer::defaultOnboardingProgress()],
                $this->mapLecturerAttributes($payload)
            ));

            // A49 — tutors are no longer major-program scoped; their reach comes from each
            // course they're actually assigned to teach. Always unscoped, regardless of any
            // majorProgramId sent (accepted for backward compatibility, never used for scope).
            $this->assignRole($user, 'tutor', null);

            /** @var Lecturer $freshLecturer */
            $freshLecturer = $lecturer->fresh();
            $created = $this->getLecturer($freshLecturer);
            $this->writeAuditLog($actor, 'CREATE', 'Lecturer', $created->id, null, array_merge($created->toArray(), ['userCreated' => $userCreated]), $request);

            // Sent only now, after every abort_if() above has already
            // passed — same reasoning as finishGeneratedPassword()'s own
            // docblock (never mail out a password for an account whose
            // profile creation might still fail a few lines later).
            $inviteMeta = $userCreated ? $this->finishGeneratedPassword($user, $generatedPassword, $emailOptions, $actor) : [];

            // Direct request, 2026-09-23: "Each time we create a tutor
            // on the portal, the tutor should also be created on
            // moodle... the role they would have on moodle is the role
            // of a teacher." pushUser() already resolves a lecturer to
            // Moodle's 'editingteacher' role (see its own docblock).
            // Deferred via dispatch(...)->afterResponse() — same
            // reasoning as MoodleReconcileService's reset-repull and
            // EnrollmentDriftService's scan-start: this app's
            // QUEUE_CONNECTION is `sync` (no real queue worker), so a
            // live Moodle API call must not hold the tutor-creation
            // request open; afterResponse() defers it until after the
            // response is already sent, without needing new queue
            // infrastructure. Re-resolves $actor by id inside the
            // closure rather than closing over the object, same
            // convention those two call sites already use.
            //
            // Bug fixed 2026-09-24, found live: a plain `function ()`
            // declared inside an instance method implicitly binds
            // `$this` even when the body never references it directly
            // (PHP's own closure-binding rule, not specific to this
            // dispatch pattern) — here that meant the ENTIRE
            // UserModuleService object graph, including its injected
            // AuthTokenService -> JwtService, whose $secret property is
            // raw base64-decoded binary, not valid UTF-8. Laravel's
            // SerializableClosure then tried to JSON-encode that bound
            // object to defer the job and failed outright with
            // "Malformed UTF-8 characters" — confirmed reproducible via
            // `php artisan tinker`, not a tinker-only artifact (the
            // same terminating-callback mechanism fires under the real
            // HTTP kernel too). Declaring this `static function`
            // prevents the implicit $this capture entirely; the
            // service itself is resolved fresh via app() inside the
            // closure instead of through $this->moodleSync.
            $userId = $user->id;
            $lecturerId = $created->id;
            $actorId = $actor->id;
            dispatch(static function () use ($userId, $lecturerId, $actorId) {
                try {
                    $syncActor = User::query()->find($actorId);
                    if ($syncActor === null) {
                        return;
                    }
                    app(MoodleSyncService::class)->pushUser($userId, $syncActor);
                } catch (Throwable $e) {
                    Log::warning('Moodle account push failed on tutor creation', ['userId' => $userId, 'lecturerId' => $lecturerId, 'error' => $e->getMessage()]);
                }
            })->afterResponse();

            return array_merge(['lecturer' => $created, 'userCreated' => $userCreated], $inviteMeta);
        });
    }

    /** Updates a lecturer's user-level fields and profile fields together, audit-logged. */
    public function updateLecturer(Lecturer $lecturer, array $payload, User $actor, Request $request): Lecturer
    {
        return DB::transaction(function () use ($lecturer, $payload, $actor, $request) {
            $lecturer = $lecturer->loadMissing('user');
            $original = $lecturer->fresh()->load('user', 'department')->toArray();

            if (isset($payload['staffNumber'])) {
                abort_if(
                    Staff::query()->where('staff_number', $payload['staffNumber'])->exists(),
                    Response::HTTP_CONFLICT,
                    'The staff number is already assigned to a staff profile.'
                );
            }

            $userAttributes = $this->mapUserAttributes($payload);
            if ($userAttributes !== []) {
                $lecturer->user->fill($userAttributes);
                $lecturer->user->save();
            }

            $lecturer->fill($this->mapLecturerAttributes($payload));
            $lecturer->save();

            /** @var Lecturer $freshLecturer */
            $freshLecturer = $lecturer->fresh();
            $updated = $this->getLecturer($freshLecturer);
            $this->writeAuditLog($actor, 'UPDATE', 'Lecturer', $updated->id, $original, $updated->toArray(), $request);

            return $updated;
        });
    }

    /**
     * tutor_onboarding_workflow.md §6, tutor_onboarding_README.md §2 —
     * admin fallback for a tutor who never got or lost their onboarding
     * email. Regenerates a password, forces a reset on next login, and
     * revokes every refresh token (mirrors AuthTokenService::
     * resetPassword()'s own revoke behavior — any device still logged in
     * with the old password is signed out), then resends the same
     * welcome email bulk-import would have sent.
     *
     * @param array{loginUrl?: string, templateId?: int} $emailOptions
     * @return array{userId: int, email: string, emailSent: bool, sentAt: string, emailError?: string}
     */
    public function resendLecturerInvite(Lecturer $lecturer, array $emailOptions, User $actor, Request $request): array
    {
        return DB::transaction(function () use ($lecturer, $emailOptions, $actor, $request) {
            $user = $lecturer->loadMissing('user')->user;
            // A fresh invitation link; the old password stops working and
            // is never sent to anyone (see sendOnboardingEmail()).
            $user->forceFill([
                'password_hash' => Hash::make(Str::password(32)),
                'must_reset_password' => true,
            ])->save();

            $this->tokens->revokeAllForUser($user->id);

            [$emailSent, $emailError] = $this->sendOnboardingEmail(
                $user,
                $emailOptions['templateId'] ?? null,
                $emailOptions['loginUrl'] ?? null,
                $actor,
            );

            $this->writeAuditLog($actor, 'RESEND_INVITE', 'Lecturer', $lecturer->id, null, ['userId' => $user->id, 'emailSent' => $emailSent], $request);
            Log::info('Lecturer invite resent', ['lecturerId' => $lecturer->id, 'userId' => $user->id, 'emailSent' => $emailSent]);

            return array_filter([
                'userId' => $user->id,
                'email' => $user->email,
                'emailSent' => $emailSent,
                'sentAt' => now()->toISOString(),
                'emailError' => $emailError,
            ], static fn($v) => $v !== null);
        });
    }

    /** Paginated staff list, filterable by search (staff number/designation/job title/user), department, and active status. */
    public function listStaff(array $filters): LengthAwarePaginator
    {
        $query = Staff::query()
            ->with(['user', 'department'])
            ->when(($filters['search'] ?? null) !== null, function (Builder $builder) use ($filters) {
                $search = trim((string) $filters['search']);

                if ($search === '') {
                    return;
                }

                $builder
                    ->where('staff_number', 'like', "%{$search}%")
                    ->orWhere('designation', 'like', "%{$search}%")
                    ->orWhere('job_title', 'like', "%{$search}%")
                    ->orWhereHas('user', fn(Builder $userQuery) => $userQuery->search($search));
            })
            ->when(($filters['departmentId'] ?? null) !== null, fn(Builder $builder) => $builder->where('department_id', $filters['departmentId']))
            ->when(array_key_exists('isActive', $filters), fn(Builder $builder) => $builder->where('is_active', (bool) $filters['isActive']))
            ->when(($filters['role'] ?? null) !== null, fn(Builder $builder) => $builder->whereHas('roles', fn(Builder $r) => $r->where('name', $filters['role'])))
            // Absent = every account, deleted ones included (the old behaviour).
            ->when(($filters['deleted'] ?? null) === 'without', fn(Builder $builder) => $builder->whereNull('deleted_at'))
            ->when(($filters['deleted'] ?? null) === 'only', fn(Builder $builder) => $builder->whereNotNull('deleted_at'))
            ->orderByDesc('id');

        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // A36 — previously accepted nowhere at all). Same reasoning and
        // same relation path as listLecturers()'s own A13 comment just
        // above: a staff member has no Program of their own, so this
        // matches a staff user holding ANY role grant scoped to this major
        // program.
        if (($filters['majorProgramId'] ?? null) !== null) {
            $majorProgramId = $filters['majorProgramId'];
            $query->whereHas('user.userRoles', fn (Builder $q) => $q->where('major_program_id', $majorProgramId));
        }

        return $this->paginate($query, $filters);
    }

    /** One staff member with user/department eager-loaded. */
    public function getStaff(Staff $staff): Staff
    {
        return $staff->loadMissing(['user', 'department']);
    }

    /**
     * Create-or-Attach, added 2026-09-23 (sandbox/create-or-attach/) —
     * accepts `payload['email']` as an alternative to `userId` (the only
     * option before today), attaching to an existing User if one resolves
     * or creating one inline if not — same findOrCreateUserForProfile()
     * helper createLecturer() uses. Was "Turns an existing user into a
     * staff member" — now also turns a bare email into one.
     *
     * @param array{sendWelcomeEmail?: bool, loginUrl?: string, templateId?: int} $emailOptions
     * @return array{staff: Staff, userCreated: bool, generatedPassword?: string, emailSent?: bool, emailError?: string}
     */
    public function createStaff(array $payload, User $actor, Request $request, array $emailOptions = []): array
    {
        return DB::transaction(function () use ($payload, $actor, $request, $emailOptions) {
            [$user, $userCreated, $generatedPassword] = $this->findOrCreateUserForProfile($payload, $actor);

            abort_if(
                Staff::query()->where('user_id', $user->id)->exists(),
                Response::HTTP_CONFLICT,
                'The selected user already has a staff profile.'
            );

            abort_if(
                Lecturer::query()->where('staff_number', $payload['staffNumber'])->exists(),
                Response::HTTP_CONFLICT,
                'The staff number is already assigned to a lecturer profile.'
            );

            $user->fill($this->mapUserAttributes($payload));
            $user->save();

            $staff = Staff::query()->create(array_merge(
                ['user_id' => $user->id],
                $this->mapStaffAttributes($payload)
            ));

            // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory A36) — staff,
            // bursary, director stay scoped. A49 (2026-09-27): hod and dean are always
            // unscoped — their reach is the department/faculty they lead, set below instead.
            $majorProgramId = $payload['majorProgramId'] ?? null;

            if (! empty($payload['roleId'])) {
                $role = Role::query()->findOrFail($payload['roleId']);
                abort_if(
                    strtolower($role->name) === 'super_admin',
                    Response::HTTP_FORBIDDEN,
                    'The super_admin role cannot be assigned through staff creation.'
                );

                $roleName = strtolower($role->name);
                $isHeadRole = in_array($roleName, ['hod', 'dean'], true);

                UserRole::query()->firstOrCreate([
                    'user_id' => $user->id,
                    'role_id' => $role->id,
                    'major_program_id' => $isHeadRole ? null : $majorProgramId,
                ]);

                if ($roleName === 'hod' && ! empty($payload['departmentId'])) {
                    Department::query()->whereKey($payload['departmentId'])->update(['hod_user_id' => $user->id]);
                }
                if ($roleName === 'dean' && ! empty($payload['facultyId'])) {
                    Faculty::query()->whereKey($payload['facultyId'])->update(['dean_user_id' => $user->id]);
                }
            } else {
                $this->assignRole($user, 'staff', $majorProgramId);
            }

            /** @var Staff $freshStaff */
            $freshStaff = $staff->fresh();
            $created = $this->getStaff($freshStaff);
            $this->writeAuditLog($actor, 'CREATE', 'Staff', $created->id, null, array_merge($created->toArray(), ['userCreated' => $userCreated]), $request);

            $inviteMeta = $userCreated ? $this->finishGeneratedPassword($user, $generatedPassword, $emailOptions, $actor) : [];

            return array_merge(['staff' => $created, 'userCreated' => $userCreated], $inviteMeta);
        });
    }

    /**
     * Same mechanism as resendLecturerInvite() — the "worth doing" Staff
     * equivalent, added 2026-09-23 (sandbox/create-or-attach/API_CONTRACTS.md
     * §2), closing the gap where a newly-auto-created Staff/Bursary/Dean/
     * HOD/Director account had no purpose-built way to get a second
     * welcome email (only the generic, not-purpose-built forgot-password
     * flow).
     *
     * @return array{userId: int, email: string, emailSent: bool, sentAt: string, emailError?: string}
     */
    public function resendStaffInvite(Staff $staff, array $emailOptions, User $actor, Request $request): array
    {
        return DB::transaction(function () use ($staff, $emailOptions, $actor, $request) {
            $user = $staff->loadMissing('user')->user;
            // A fresh invitation link; the old password stops working and
            // is never sent to anyone (see sendOnboardingEmail()).
            $user->forceFill([
                'password_hash' => Hash::make(Str::password(32)),
                'must_reset_password' => true,
            ])->save();

            $this->tokens->revokeAllForUser($user->id);

            [$emailSent, $emailError] = $this->sendOnboardingEmail(
                $user,
                $emailOptions['templateId'] ?? null,
                $emailOptions['loginUrl'] ?? null,
                $actor,
            );

            $this->writeAuditLog($actor, 'RESEND_INVITE', 'Staff', $staff->id, null, ['userId' => $user->id, 'emailSent' => $emailSent], $request);
            Log::info('Staff invite resent', ['staffId' => $staff->id, 'userId' => $user->id, 'emailSent' => $emailSent]);

            return array_filter([
                'userId' => $user->id,
                'email' => $user->email,
                'emailSent' => $emailSent,
                'sentAt' => now()->toISOString(),
                'emailError' => $emailError,
            ], static fn($v) => $v !== null);
        });
    }

    /** Updates a staff member's user-level fields and profile fields together, audit-logged. */
    public function updateStaff(Staff $staff, array $payload, User $actor, Request $request): Staff
    {
        return DB::transaction(function () use ($staff, $payload, $actor, $request) {
            $staff = $staff->loadMissing('user');
            $original = $staff->fresh()->load('user', 'department')->toArray();

            if (isset($payload['staffNumber'])) {
                abort_if(
                    Lecturer::query()->where('staff_number', $payload['staffNumber'])->exists(),
                    Response::HTTP_CONFLICT,
                    'The staff number is already assigned to a lecturer profile.'
                );
            }

            $userAttributes = $this->mapUserAttributes($payload);
            if ($userAttributes !== []) {
                $staff->user->fill($userAttributes);
                $staff->user->save();
            }

            $staff->fill($this->mapStaffAttributes($payload));
            $staff->save();

            /** @var Staff $freshStaff */
            $freshStaff = $staff->fresh();
            $updated = $this->getStaff($freshStaff);
            $this->writeAuditLog($actor, 'UPDATE', 'Staff', $updated->id, $original, $updated->toArray(), $request);

            return $updated;
        });
    }

    /** Clamps limit/page from the filter array and paginates the query, shared by every list*() method. */
    private function paginate(Builder|\Illuminate\Database\Query\Builder $query, array $filters): LengthAwarePaginator
    {
        $limit = min(max((int) ($filters['limit'] ?? 15), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        return $query->paginate($limit, ['*'], 'page', $page);
    }

    /** Maps camelCase payload keys to the `users` table's snake_case columns, dropping unset fields. */
    private function mapUserAttributes(array $payload): array
    {
        return array_filter([
            'email' => $payload['email'] ?? null,
            'username' => $payload['username'] ?? null,
            'first_name' => $payload['firstName'] ?? null,
            'middle_name' => $payload['middleName'] ?? null,
            'last_name' => $payload['lastName'] ?? null,
            'phone_number' => $payload['phoneNumber'] ?? null,
            'avatar' => $payload['avatar'] ?? null,
            'is_active' => $payload['isActive'] ?? null,
            'is_verified' => $payload['isVerified'] ?? null,
        ], static fn($value) => $value !== null);
    }

    /** Maps camelCase payload keys to the `students` table's snake_case columns, dropping unset fields. */
    private function mapStudentAttributes(array $payload): array
    {
        return array_filter([
            'program_id' => $payload['programId'] ?? null,
            'current_level_id' => $payload['currentLevelId'] ?? null,
            'mode_of_study' => $payload['modeOfStudy'] ?? null,
            'status' => $payload['status'] ?? null,
            'contact_address' => $payload['contactAddress'] ?? null,
            'permanent_address' => $payload['permanentAddress'] ?? null,
            'guardian_name' => $payload['guardianName'] ?? null,
            'guardian_phone' => $payload['guardianPhone'] ?? null,
            'guardian_email' => $payload['guardianEmail'] ?? null,
            'guardian_address' => $payload['guardianAddress'] ?? null,
        ], static fn($value) => $value !== null);
    }

    /** Maps camelCase payload keys to the `lecturers` table's snake_case columns, dropping unset fields. */
    private function mapLecturerAttributes(array $payload): array
    {
        return array_filter([
            'staff_number' => $payload['staffNumber'] ?? null,
            'department_id' => $payload['departmentId'] ?? null,
            'designation' => $payload['designation'] ?? null,
            'specialization' => $payload['specialization'] ?? null,
            'office_location' => $payload['officeLocation'] ?? null,
            'office_phone' => $payload['officePhone'] ?? null,
            'date_of_birth' => $payload['dateOfBirth'] ?? null,
            'gender' => $payload['gender'] ?? null,
            'nationality' => $payload['nationality'] ?? null,
            'state_of_origin' => $payload['stateOfOrigin'] ?? null,
            'qualifications' => $payload['qualifications'] ?? null,
            'research_areas' => $payload['researchAreas'] ?? null,
            'publications' => $payload['publications'] ?? null,
            'bio' => $payload['bio'] ?? null,
        ], static fn($value) => $value !== null);
    }

    /** Maps camelCase payload keys to the `staff` table's snake_case columns, dropping unset fields. */
    private function mapStaffAttributes(array $payload): array
    {
        return array_filter([
            'staff_number' => $payload['staffNumber'] ?? null,
            'department_id' => $payload['departmentId'] ?? null,
            'designation' => $payload['designation'] ?? null,
            'job_title' => $payload['jobTitle'] ?? null,
            'office_location' => $payload['officeLocation'] ?? null,
            'office_phone' => $payload['officePhone'] ?? null,
            'date_of_birth' => $payload['dateOfBirth'] ?? null,
            'gender' => $payload['gender'] ?? null,
            'nationality' => $payload['nationality'] ?? null,
            'state_of_origin' => $payload['stateOfOrigin'] ?? null,
        ], static fn($value) => $value !== null);
    }

    /** Grants a user a role by name, creating the role row itself if it doesn't already exist. */
    private function assignRole(User $user, string $roleName, ?int $majorProgramId = null): void
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['description' => ucfirst($roleName)]
        );

        UserRole::query()->firstOrCreate([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'major_program_id' => $majorProgramId,
        ]);
    }

    /** Records one audit trail entry (who, what action, before/after state, request metadata). */
    private function writeAuditLog(
        User $actor,
        string $action,
        string $entityType,
        int $entityId,
        ?array $oldValues,
        array $newValues,
        Request $request
    ): void {
        AuditLog::query()->create([
            'user_id' => $actor->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'old_values' => $oldValues === null ? null : json_encode($oldValues, JSON_THROW_ON_ERROR),
            'new_values' => json_encode($newValues, JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    // ─── Bulk import (CSV/Excel) ────────────────────────────────
    //
    // superadmin/admin/hod upload a spreadsheet; each row's `role` column
    // drives which table(s) it writes to. A `student` row must reference
    // an EXISTING user with an already-ACCEPTED admission (there is no way
    // to fabricate an application/admission from a spreadsheet row, and we
    // deliberately don't try to) — it either promotes them via the same
    // StudentCreationService::createFromAdmission() the payment flow uses
    // (imported=true), or updates an existing Student row. A `tutor`
    // ("lecturer" is accepted as an alias)/`staff` row may create BOTH the
    // User and the profile row in one pass if no matching user exists yet.
    // Every other role is User+role only, same as POST /auth/users. Every
    // row runs in its own transaction and failure is per-row, never
    // aborting the rest of the file — see bulkImportUsers()'s return shape.

    /**
     * @param array{sendWelcomeEmail?: bool, loginUrl?: string, templateId?: int} $emailOptions
     * @return array{total: int, succeeded: int, failed: int, results: array<int, array<string, mixed>>}
     */
    public function bulkImportUsers(UploadedFile $file, User $actor, Request $request, array $emailOptions = []): array
    {
        $rows = $this->parseImportRows($file);
        $results = [];

        foreach ($rows as $rowNumber => $row) {
            try {
                $results[] = DB::transaction(fn() => $this->processImportRow($row, $rowNumber, $actor, $emailOptions));
            } catch (Throwable $e) {
                $message = $e instanceof HttpException ? $e->getMessage() : ('Unexpected error: ' . $e->getMessage());

                Log::warning('Bulk user import row failed', [
                    'actorId' => $actor->id,
                    'row' => $rowNumber,
                    'email' => $row['email'] ?? null,
                    'role' => $row['role'] ?? null,
                    'error' => $message,
                ]);

                $results[] = [
                    'row' => $rowNumber,
                    'email' => $row['email'] ?? null,
                    'role' => $row['role'] ?? null,
                    'success' => false,
                    'error' => $message,
                ];
            }
        }

        $succeeded = count(array_filter($results, static fn(array $r) => $r['success']));
        $failed = count($results) - $succeeded;

        AuditLog::query()->create([
            'user_id' => $actor->id,
            'action' => 'BULK_IMPORT',
            'entity_type' => 'User',
            'entity_id' => $actor->id,
            'old_values' => null,
            'new_values' => json_encode(['totalRows' => count($results), 'succeeded' => $succeeded, 'failed' => $failed], JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
        Log::info('Bulk user import completed', ['actorId' => $actor->id, 'total' => count($results), 'succeeded' => $succeeded, 'failed' => $failed]);

        return ['total' => count($results), 'succeeded' => $succeeded, 'failed' => $failed, 'results' => $results];
    }

    /**
     * @return array<int, array<string, mixed>> keyed by CSV row number (header = row 1)
     *
     * CSV/TXT only, parsed with PHP's own fgetcsv() - no third-party dependency.
     * XLSX/XLS/XLSM are rejected by BulkImportUsersRequest's mimes rule before
     * this ever runs. That's a deliberate, temporary scope cut: the only fully
     * patched Excel-parsing library (phpoffice/phpspreadsheet ^5.9, needed to
     * avoid a critical unpatched RCE/SSRF in older versions - see
     * bulk_import_sample.csv's neighboring notes) requires PHP 8.2+, and this
     * server's EasyApache profile has no PHP-FPM package built for any PHP 8.x
     * version (confirmed via WHM MultiPHP Manager 2026-08-21) - only the CLI
     * binaries exist, not the FPM pool that actually serves HTTP requests.
     * Re-add phpspreadsheet and Excel support once that's resolved.
     */
    private function parseImportRows(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        abort_if($handle === false, Response::HTTP_UNPROCESSABLE_ENTITY, 'Could not read the uploaded file.');

        try {
            $header = fgetcsv($handle);
            if ($header === false) {
                return [];
            }

            $headerKeys = array_map(fn($h) => $this->normalizeImportHeader((string) $h), $header);

            $rows = [];
            $rowNumber = 1;

            while (($line = fgetcsv($handle)) !== false) {
                $rowNumber++;

                $hasData = false;
                foreach ($line as $cell) {
                    if (trim((string) $cell) !== '') {
                        $hasData = true;
                        break;
                    }
                }
                if (!$hasData) {
                    continue;
                }

                $row = [];
                foreach ($headerKeys as $i => $key) {
                    if ($key === null) {
                        continue;
                    }
                    $value = $line[$i] ?? null;
                    $row[$key] = is_string($value) ? trim($value) : $value;
                }

                $rows[$rowNumber] = $row;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /** Maps a spreadsheet header cell (any casing/spacing) to the canonical camelCase key used below, or null if unrecognized. */
    private function normalizeImportHeader(string $header): ?string
    {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $header) ?? '');

        $map = [
            'email' => 'email', 'username' => 'username', 'password' => 'password',
            'firstname' => 'firstName', 'middlename' => 'middleName', 'lastname' => 'lastName',
            'phonenumber' => 'phoneNumber', 'phone' => 'phoneNumber', 'role' => 'role',
            'admissionid' => 'admissionId',
            'staffnumber' => 'staffNumber', 'departmentid' => 'departmentId',
            'designation' => 'designation', 'jobtitle' => 'jobTitle',
            'specialization' => 'specialization', 'officelocation' => 'officeLocation', 'officephone' => 'officePhone',
            'dateofbirth' => 'dateOfBirth', 'gender' => 'gender', 'nationality' => 'nationality',
            'stateoforigin' => 'stateOfOrigin', 'qualifications' => 'qualifications',
            'researchareas' => 'researchAreas', 'publications' => 'publications', 'bio' => 'bio',
            'currentlevelid' => 'currentLevelId', 'modeofstudy' => 'modeOfStudy', 'status' => 'status',
            'contactaddress' => 'contactAddress', 'permanentaddress' => 'permanentAddress',
            'guardianname' => 'guardianName', 'guardianphone' => 'guardianPhone',
            'guardianemail' => 'guardianEmail', 'guardianaddress' => 'guardianAddress',
        ];

        return $map[$normalized] ?? null;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{sendWelcomeEmail?: bool, loginUrl?: string, templateId?: int} $emailOptions
     */
    private function processImportRow(array $row, int $rowNumber, User $actor, array $emailOptions = []): array
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        $roleName = strtolower(trim((string) ($row['role'] ?? '')));
        $roleName = self::ROLE_ALIASES[$roleName] ?? $roleName;

        abort_if($email === '', Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing email.");
        abort_if($roleName === '', Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing role.");

        $role = Role::query()->where('name', $roleName)->first();
        abort_if($role === null, Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: unknown role \"{$roleName}\".");

        abort_if(
            $roleName === 'super_admin' && !$actor->hasAnyRole('super_admin'),
            Response::HTTP_FORBIDDEN,
            "Row {$rowNumber}: only a super_admin may assign the super_admin role via import."
        );

        if ($roleName === 'student') {
            return $this->importStudentRow($row, $rowNumber, $email);
        }

        if (in_array($roleName, ['tutor', 'staff'], true)) {
            return $this->importProfileRow($row, $rowNumber, $email, $roleName, $actor, $emailOptions);
        }

        return $this->importPlainRoleRow($row, $rowNumber, $email, $role, $actor, $emailOptions);
    }

    /**
     * A student row promotes/updates an EXISTING user's Student record from
     * an already-accepted Admission — see this section's opening comment
     * for why a student can never be fabricated purely from a file row.
     */
    private function importStudentRow(array $row, int $rowNumber, string $email): array
    {
        $user = User::query()->where('email', $email)->first();
        abort_if(
            $user === null,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "Row {$rowNumber}: no existing account for {$email} — a student row must reference someone who already registered and has an accepted admission."
        );

        $admissionId = (int) ($row['admissionId'] ?? 0);
        abort_if($admissionId <= 0, Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing or invalid admissionId.");

        /** @var Admission|null $admission */
        $admission = Admission::query()->with('application')->find($admissionId);
        abort_if($admission === null, Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: admission {$admissionId} not found.");
        abort_if(
            $admission->application === null || $admission->application->user_id !== $user->id,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "Row {$rowNumber}: admission {$admissionId} does not belong to {$email}."
        );
        abort_if(
            $admission->status !== 'ACCEPTED',
            Response::HTTP_UNPROCESSABLE_ENTITY,
            "Row {$rowNumber}: admission {$admissionId} is not ACCEPTED (status: {$admission->status})."
        );

        $existingStudent = Student::query()->where('user_id', $user->id)->first();

        if ($existingStudent === null) {
            $student = $this->studentCreation->createFromAdmission($user->id, imported: true);

            return [
                'row' => $rowNumber, 'email' => $email, 'role' => 'student', 'success' => true,
                'action' => 'created', 'userId' => $user->id, 'studentId' => $student->id,
            ];
        }

        $updates = $this->mapStudentAttributes($row);
        if ($updates !== []) {
            $existingStudent->fill($updates);
            $existingStudent->save();
        }

        return [
            'row' => $rowNumber, 'email' => $email, 'role' => 'student', 'success' => true,
            'action' => 'updated', 'userId' => $user->id, 'studentId' => $existingStudent->id,
        ];
    }

    /** A tutor/staff row may create both the User and the profile row together if no matching user exists yet. */
    private function importProfileRow(array $row, int $rowNumber, string $email, string $roleName, User $actor, array $emailOptions = []): array
    {
        $user = User::query()->where('email', $email)->first();
        $created = false;
        $generatedPassword = null;

        if ($user === null) {
            [$user, $generatedPassword] = $this->createImportedUser($row, $email, $actor);
            $created = true;
        } else {
            $updates = $this->mapUserAttributes($row);
            if ($updates !== []) {
                $user->fill($updates);
                $user->save();
            }
        }

        $profileModel = $roleName === 'tutor' ? Lecturer::class : Staff::class;
        $existingProfile = $profileModel::query()->where('user_id', $user->id)->first();

        if ($existingProfile === null) {
            $staffNumber = trim((string) ($row['staffNumber'] ?? ''));
            abort_if($staffNumber === '', Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing staffNumber.");
            abort_if(
                Lecturer::query()->where('staff_number', $staffNumber)->exists()
                    || Staff::query()->where('staff_number', $staffNumber)->exists(),
                Response::HTTP_CONFLICT,
                "Row {$rowNumber}: staffNumber \"{$staffNumber}\" is already assigned."
            );

            $attributes = $roleName === 'tutor' ? $this->mapLecturerAttributes($row) : $this->mapStaffAttributes($row);

            abort_if(empty($attributes['designation']), Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing designation.");

            if ($roleName === 'tutor') {
                abort_if(empty($attributes['department_id']), Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing departmentId.");
            } else {
                abort_if(empty($attributes['job_title']), Response::HTTP_UNPROCESSABLE_ENTITY, "Row {$rowNumber}: missing jobTitle.");
            }

            $attributes['staff_number'] = $staffNumber;
            $attributes['user_id'] = $user->id;
            $attributes['imported_at'] = now();

            if ($roleName === 'tutor') {
                $attributes['onboarding_progress'] = Lecturer::defaultOnboardingProgress();
            }

            $profile = $profileModel::query()->create($attributes);
            $profileId = $profile->id;
            $action = $created ? 'created_user_and_profile' : 'created_profile';
        } else {
            $attributes = $roleName === 'tutor' ? $this->mapLecturerAttributes($row) : $this->mapStaffAttributes($row);
            if ($attributes !== []) {
                $existingProfile->fill($attributes);
                $existingProfile->save();
            }
            $profileId = $existingProfile->id;
            $action = 'updated';
        }

        $this->assignRole($user, $roleName);

        return array_merge(
            [
                'row' => $rowNumber, 'email' => $email, 'role' => $roleName, 'success' => true,
                'action' => $action, 'userId' => $user->id, 'profileId' => $profileId,
            ],
            $this->finishGeneratedPassword($user, $generatedPassword, $emailOptions, $actor)
        );
    }

    /** Any role with no profile table (admin, super_admin, hod, dean, bursary, director, guest): User + role only. */
    private function importPlainRoleRow(array $row, int $rowNumber, string $email, Role $role, User $actor, array $emailOptions = []): array
    {
        $user = User::query()->where('email', $email)->first();
        $created = false;
        $generatedPassword = null;

        if ($user === null) {
            [$user, $generatedPassword] = $this->createImportedUser($row, $email, $actor);
            $created = true;
        } else {
            $updates = $this->mapUserAttributes($row);
            if ($updates !== []) {
                $user->fill($updates);
                $user->save();
            }
        }

        $this->assignRole($user, $role->name);

        return array_merge(
            [
                'row' => $rowNumber, 'email' => $email, 'role' => $role->name, 'success' => true,
                'action' => $created ? 'created' : 'updated', 'userId' => $user->id,
            ],
            $this->finishGeneratedPassword($user, $generatedPassword, $emailOptions, $actor)
        );
    }

    /**
     * Create-or-Attach, added 2026-09-23 (sandbox/create-or-attach/) —
     * shared by createLecturer()/createStaff(). `payload['userId']` is
     * always an existing-account attach (unchanged, `firstOrFail()`
     * still 404s on a bad id — creating a brand-new account has no id to
     * give yet, so only `email` can trigger create-on-miss).
     * `payload['email']` attaches to that User if one already exists, or
     * creates one inline — reusing bulk-import's own createImportedUser()
     * (auto-generated password, `imported_at`/`imported_by` stamped the
     * same way bulk-import already stamps an administratively-created
     * account — accurate in spirit here too: this account didn't come
     * through self-registration or POST /auth/users either).
     *
     * @return array{0: User, 1: bool, 2: ?string} [$user, $userCreated, $generatedPassword]
     */
    private function findOrCreateUserForProfile(array $payload, User $actor): array
    {
        if (isset($payload['email'])) {
            $user = User::query()->where('email', $payload['email'])->lockForUpdate()->first();

            if ($user === null) {
                [$user, $generatedPassword] = $this->createImportedUser(
                    [
                        'firstName' => $payload['firstName'] ?? null,
                        'middleName' => $payload['middleName'] ?? null,
                        'lastName' => $payload['lastName'] ?? null,
                        'phoneNumber' => $payload['phoneNumber'] ?? null,
                    ],
                    $payload['email'],
                    $actor,
                );

                return [$user, true, $generatedPassword];
            }

            return [$user, false, null];
        }

        $user = User::query()->lockForUpdate()->whereKey($payload['userId'])->firstOrFail();

        return [$user, false, null];
    }

    /**
     * Creates a User for a bulk-import row with no prior account. Stamps
     * `imported_at`/`imported_by` — this codebase's "insignia" that the
     * account didn't come through self-registration or POST /auth/users.
     * If the file supplied no password, generates one and returns it
     * (plaintext, once) alongside the User — there's no outbound-mail
     * infra in this environment, same reasoning as auth's devResetToken
     * stand-in, so the admin retrieves it directly from the response.
     *
     * @return array{0: User, 1: ?string}
     */
    private function createImportedUser(array $row, string $email, User $actor): array
    {
        $username = trim((string) ($row['username'] ?? '')) ?: $this->deriveUsernameFromEmail($email);

        $suppliedPassword = trim((string) ($row['password'] ?? ''));
        $generatedPassword = $suppliedPassword === '' ? Str::password(14) : null;

        $user = User::query()->create([
            'email' => $email,
            'username' => $username,
            'password_hash' => Hash::make($suppliedPassword !== '' ? $suppliedPassword : $generatedPassword),
            'first_name' => $row['firstName'] ?? null,
            'middle_name' => $row['middleName'] ?? null,
            'last_name' => $row['lastName'] ?? null,
            'phone_number' => $row['phoneNumber'] ?? null,
            'is_active' => true,
            'is_verified' => true,
            'must_reset_password' => $generatedPassword !== null,
            'imported_at' => now(),
            'imported_by' => $actor->id,
        ]);

        return [$user, $generatedPassword];
    }

    /**
     * tutor_onboarding_workflow.md §1-2, §4. Deliberately called at the
     * VERY END of the row handler, after every abort_if validation for
     * that row has already passed — sending the email any earlier risks
     * mailing out a password for a User the same DB transaction later
     * rolls back (e.g. a missing departmentId discovered a few lines
     * later). Not called at all if no password was generated (an
     * existing user, or the row supplied its own password) — nothing to
     * onboard in that case.
     *
     * sendWelcomeEmail now defaults to true — welcome emails go out for
     * every generated-password lecturer unless the caller explicitly opts
     * out with sendWelcomeEmail: false.
     *
     * @param array{sendWelcomeEmail?: bool, loginUrl?: string, templateId?: int} $emailOptions
     * @return array{setPasswordUrl?: string, emailSent?: bool, emailError?: string}
     */
    private function finishGeneratedPassword(User $user, ?string $generatedPassword, array $emailOptions, User $actor): array
    {
        if ($generatedPassword === null) {
            return [];
        }

        // The generated password is never shown or sent: the person sets
        // their own through the invitation link. With the email turned
        // off, the link comes back for the admin to pass on instead.
        if (($emailOptions['sendWelcomeEmail'] ?? true) === false) {
            return ['setPasswordUrl' => $this->tokens->passwordSetupUrl($this->tokens->createPasswordSetupToken($user))];
        }

        [$emailSent, $emailError] = $this->sendOnboardingEmail(
            $user,
            $emailOptions['templateId'] ?? null,
            $emailOptions['loginUrl'] ?? null,
            $actor,
        );

        // generatedPassword is intentionally OMITTED here, not just left
        // null — it must never reach the HTTP response once an email
        // claims to carry it.
        return array_filter([
            'emailSent' => $emailSent,
            'emailError' => $emailError,
        ], static fn($v) => $v !== null);
    }

    /**
     * @return array{0: bool, 1: ?string} [emailSent, emailError]
     */
    public function sendOnboardingEmail(User $user, ?int $templateId, ?string $loginUrl, User $actor): array
    {
        // Never "not configured": the default welcome template is created
        // on the spot if it is missing (e.g. after an Instance Reset).
        $resolvedTemplateId = $templateId ?? WelcomeEmailTemplate::ensure();

        $notification = $this->notification->send([
            'userId' => $user->id,
            'templateId' => $resolvedTemplateId,
            'subject' => '',
            'body' => '',
            'channel' => 'EMAIL',
            'variables' => [
                'setPasswordUrl' => $this->tokens->passwordSetupUrl($this->tokens->createPasswordSetupToken($user)),
                'expiresInDays' => (string) AuthTokenService::PASSWORD_SETUP_TTL_DAYS,
                'loginUrl' => $loginUrl ?? (rtrim((string) config('app.frontend_url'), '/') . '/auth/signin'),
            ],
        ], $actor);

        if ($notification->status === 'SENT') {
            return [true, null];
        }

        return [false, $notification->failure_reason ?? 'Email delivery failed for an unknown reason.'];
    }

    private function deriveUsernameFromEmail(string $email): string
    {
        $base = Str::slug(explode('@', $email)[0] ?? 'user', '_') ?: 'user';
        $username = $base;
        $suffix = 1;

        while (User::query()->where('username', $username)->exists()) {
            $suffix++;
            $username = $base . $suffix;
        }

        return $username;
    }
}
