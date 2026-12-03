<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\People;
use App\Modules\LegacyMigration\Support\RunContext;
use App\Modules\LegacyMigration\Support\StepBlockedException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 5 - students. The old portal keeps students in two tables:
 *   application_payments (students who applied online - the main login)
 *   users (role STUDENT - older/imported students)
 * A person on both (same reg number or email) becomes ONE account; the
 * application_payments row wins. A student = a row with a reg number.
 */
class StudentsStep extends Step
{
    public function key(): string
    {
        return 'students';
    }

    public function title(): string
    {
        return 'Students';
    }

    public function description(): string
    {
        return 'Creates an account and student record for everyone with a reg number (from both old tables, merged when it is the same person). They keep their password and sign in with their email or reg number. Bio-data comes from their application form.';
    }

    public function legacyTables(): array
    {
        return ['application_payments', 'users'];
    }

    public function legacyCount(ConnectionInterface $legacy): ?int
    {
        try {
            return $legacy->table('application_payments')->whereNull('deleted_at')->whereNotNull('reg_number')->where('reg_number', '<>', '')->count()
                + $legacy->table('users')->whereNull('deleted_at')->where('role', 'STUDENT')->count();
        } catch (Throwable) {
            return null;
        }
    }

    public function entities(): array
    {
        return ['student'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        // Every student needs a programme. With none at all (e.g. after an
        // Instance Reset), stop once with the fix instead of failing each
        // student with the same error.
        if (! DB::table('programs')->exists()) {
            throw new StepBlockedException('No programmes exist in this app. Run Academic structure as a live run (not a dry run) first, then run Students again.');
        }

        $people = new People($ctx, $lookups);

        $this->eachLegacy($ctx, 'application_payments', fn ($a) => $ctx->atomic('student', 'application_payments', $a->id, function () use ($ctx, $lookups, $people, $a) {
            if (($studentId = $ctx->mapGet('application_payments', $a->id, 'student')) !== null) {
                if ($ctx->refreshes($a->email ?? null)) {
                    $this->refresh($ctx, $lookups, $studentId, $a);

                    return;
                }
                $ctx->skip('student', 'Already migrated in an earlier run (application_payments table).');

                return;
            }
            $form = $people->form($a->id);
            $this->createStudent($ctx, $lookups, $people, 'application_payments', $a, $form, self::status($a->status ?? null));
        }), fn ($q) => $q->whereNull('deleted_at')->whereNotNull('reg_number')->where('reg_number', '<>', ''), 'Students (application_payments)');

        $this->eachLegacy($ctx, 'users', fn ($u) => $ctx->atomic('student', 'users', $u->id, function () use ($ctx, $lookups, $people, $u) {
            if (($studentId = $ctx->mapGet('users', $u->id, 'student')) !== null) {
                if ($ctx->refreshes($u->email ?? null)) {
                    $this->refresh($ctx, $lookups, $studentId, $u);

                    return;
                }
                $ctx->skip('student', 'Already migrated in an earlier run (users table).');

                return;
            }
            if (trim((string) $u->reg_number) === '') {
                $this->withoutRegNumber($ctx, $u);

                return;
            }

            // Same person already migrated from application_payments?
            $twinRow = $ctx->legacy->table('application_payments')->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereRaw('UPPER(TRIM(reg_number)) = ?', [Str::upper(trim($u->reg_number))])
                    ->when(LegacyValues::email($u->email) !== null, fn ($q) => $q->orWhereRaw('LOWER(TRIM(email)) = ?', [LegacyValues::email($u->email)])))
                ->orderBy('id')->first(['id', 'email', 'first_name', 'last_name']);
            $twin = $twinRow?->id;
            // Same reg number but a different name and email (2026-11-29): not the same person.
            if ($twinRow !== null && ! self::samePerson($u, $twinRow)) {
                $ctx->error('REG_NUMBER_CLASH', 'student', 'users', $u->id, "Reg number {$u->reg_number} is also on application_payments #{$twinRow->id} ({$twinRow->first_name} {$twinRow->last_name}, {$twinRow->email}), a different name and email, so this row was not linked to that student. If it is a real student, correct the reg number in the old database and re-run; otherwise mark this resolved.",
                    ['applicationPaymentsId' => $twinRow->id, 'email' => $u->email]);
                $ctx->count('student', 'failed');

                return;
            }
            if ($twin !== null && ($userId = $ctx->mapGet('application_payments', $twin, 'user')) !== null) {
                $ctx->mapPut('users', $u->id, 'user', 'users', $userId);
                if (($studentId = $ctx->mapGet('application_payments', $twin, 'student')) !== null) {
                    $ctx->mapPut('users', $u->id, 'student', 'students', $studentId);
                }
                $ctx->info('MERGED_DUPLICATE', 'student', 'users', $u->id, "Same student as application_payments #$twin; linked to the same account.", ['applicationPaymentsId' => $twin]);
                $ctx->skip('student', 'Same student as an application_payments record (same reg number or email); linked to that account instead.');

                return;
            }

            $this->createStudent($ctx, $lookups, $people, 'users', $u, null, self::status($u->status ?? null));
        }), fn ($q) => $q->whereNull('deleted_at')->where('role', 'STUDENT'), 'Students (users)');
    }

    /**
     * A users row marked STUDENT with no reg number (2026-11-12: 8 such rows
     * failed every run). The old portal gives the reg number on the
     * application (application_payments), so look there by email first:
     *  - the application has a reg number and was imported as a student:
     *    same person, link to that account;
     *  - the application has no reg number: never admitted, so an applicant
     *    (the Applicants step imports them), not a failed student;
     *  - no application with this email: a real error (likely a test or
     *    unused account); the message says how to fix or dismiss it.
     */
    private function withoutRegNumber(RunContext $ctx, object $u): void
    {
        $email = LegacyValues::email($u->email);
        $app = $email === null ? null : $ctx->legacy->table('application_payments')->whereNull('deleted_at')
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->orderByRaw("CASE WHEN reg_number IS NULL OR reg_number = '' THEN 1 ELSE 0 END")->orderBy('id')
            ->first(['id', 'reg_number']);

        if ($app !== null && trim((string) $app->reg_number) !== '') {
            $studentId = $ctx->mapGet('application_payments', $app->id, 'student');
            $userId = $ctx->mapGet('application_payments', $app->id, 'user');
            if ($studentId !== null && $userId !== null) {
                $ctx->mapPut('users', $u->id, 'user', 'users', $userId);
                $ctx->mapPut('users', $u->id, 'student', 'students', $studentId);
                $ctx->info('MERGED_DUPLICATE', 'student', 'users', $u->id, "No reg number on this users row, but application_payments #{$app->id} (same email) has reg number {$app->reg_number} and was imported as a student; linked to that account.", ['applicationPaymentsId' => $app->id]);
                $ctx->skip('student', 'No reg number, but the same email has an imported student application; linked to it.');

                return;
            }
            $ctx->error('NO_REG_NUMBER', 'student', 'users', $u->id, "No reg number on this users row. application_payments #{$app->id} (same email) has reg number {$app->reg_number} but was not imported as a student: fix the error on that row first, then re-run.", ['email' => $u->email, 'applicationPaymentsId' => $app->id]);
            $ctx->count('student', 'failed');

            return;
        }

        if ($app !== null) {
            $userId = $ctx->mapGet('application_payments', $app->id, 'user');
            if ($userId !== null) {
                $ctx->mapPut('users', $u->id, 'user', 'users', $userId);
            }
            $ctx->info('STUDENT_ROLE_WITHOUT_ADMISSION', 'student', 'users', $u->id, "Marked STUDENT in the old users table, but neither it nor application_payments #{$app->id} (same email) has a reg number, so they were never admitted. Imported as an applicant by the Applicants step, not as a student.", ['applicationPaymentsId' => $app->id]);
            $ctx->skip('student', 'Student role but never given a reg number: an applicant (Applicants step), not a student.');

            return;
        }

        $ctx->error('NO_REG_NUMBER', 'student', 'users', $u->id, 'Marked STUDENT in the old users table, but it has no reg number and there is no application with this email, so no student record can be created. If this is a real student, add the reg number in the old database and re-run. If it is a test or unused account, mark this issue resolved.', ['email' => $u->email]);
        $ctx->count('student', 'failed');
    }

    /** Same person: same email, or a first or last name in common. */
    private static function samePerson(object $a, object $b): bool
    {
        $email = fn ($o) => LegacyValues::email($o->email ?? null);
        if ($email($a) !== null && $email($a) === $email($b)) {
            return true;
        }
        $names = fn ($o) => array_filter(array_map(fn ($n) => Str::lower(trim((string) $n)), [$o->first_name ?? null, $o->last_name ?? null]));

        return array_intersect($names($a), $names($b)) !== [];
    }

    /**
     * VALID action (2026-11-13): an already-migrated student's status and
     * level brought up to date from the old portal.
     */
    private function refresh(RunContext $ctx, Lookups $lookups, int $studentId, object $row): void
    {
        $current = DB::table('students')->where('id', $studentId)->first(['status', 'current_level_id']);
        if ($current === null) {
            $ctx->skip('student', 'Already migrated, but the student record is gone.');

            return;
        }
        $changes = [];
        $status = self::status($row->status ?? null);
        if ($current->status !== $status) {
            $changes['status'] = $status;
        }
        $level = LegacyValues::level($row->level ?? null);
        $levelId = $level !== null ? $lookups->levelId($level) : null;
        if ($levelId !== null && (int) $current->current_level_id !== $levelId) {
            $changes['current_level_id'] = $levelId;
        }
        if ($changes === []) {
            $ctx->skip('student', 'Already migrated; status and level already match the old portal.');

            return;
        }
        $ctx->update('students', $studentId, $changes);
        $ctx->count('student', 'updated');
    }

    /** Old status (users.status / application_payments.status: active, inactive, graduated, suspended) -> students.status. */
    private static function status(?string $old): string
    {
        return match (Str::lower(trim((string) $old))) {
            'graduated' => 'GRADUATED',
            'suspended' => 'SUSPENDED',
            default => 'ACTIVE',
        };
    }

    private function createStudent(RunContext $ctx, Lookups $lookups, People $people, string $table, object $row, ?object $form, string $status): void
    {
        $matric = trim((string) $row->reg_number);
        if (DB::table('students')->where('matric_number', $matric)->exists()
            && ! DB::table('legacy_id_map')->where('entity', 'student')->whereIn('new_id', DB::table('students')->where('matric_number', $matric)->select('id'))->exists()) {
            $ctx->error('MATRIC_TAKEN', 'student', $table, $row->id, "Matric number $matric already belongs to a student this migration did not create.");
            $ctx->count('student', 'failed');

            return;
        }

        if ($people->leftOutAsStaff($table, $row, 'student')) {
            return;
        }
        $type = LegacyValues::programType($row->program);
        $programId = $lookups->programId($row->department_id, $type);
        if ($programId === null) {
            $dept = (int) ($row->department_id ?? 0);
            // The old departments table names it department_name (see
            // config/legacy_schema_map.php); only for the message, so a
            // lookup failure must never replace the real error.
            try {
                $deptName = $dept > 0 ? $ctx->legacy->table('departments')->where('id', $dept)->value('department_name') : null;
            } catch (\Throwable) {
                $deptName = null;
            }
            $which = $dept > 0 ? "old department #$dept" . ($deptName ? " ($deptName)" : '') : 'students with no department (ODL General Studies)';
            $degree = config("legacy_migration.program_types.$type.degree_type", $type);
            throw new \RuntimeException("No $degree programme exists for $which. Run Academic structure as a live run (a dry run creates nothing), then run this step again.");
        }
        $levelNumber = LegacyValues::level($row->level);
        if ($levelNumber === null) {
            $ctx->warning('LEVEL_DEFAULTED', 'student', $table, $row->id, 'Level "' . ($row->level ?? '') . '" is unknown; the student is put in 100 level. Correct it in Students.');
        }
        $levelId = $lookups->levelId($levelNumber ?? 100);

        $userId = $people->createUser($table, $row, ['student'], $matric, 'student');
        if ($userId === null) {
            return;
        }
        // The applicant role, if any, goes once someone is a student (as StudentCreationService does).
        if ($userId > 0 && ($applicant = $lookups->roleId('applicant')) !== null) {
            DB::table('user_roles')->where('user_id', $userId)->where('role_id', $applicant)->delete();
        }

        $session = LegacyValues::session($row->academic_session ?? null) ?? LegacyValues::session($row->start_year ?? null);
        $admissionDate = LegacyValues::date($row->created_at ?? null)
            ?? ($session !== null ? substr($session, 0, 4) . '-09-01 00:00:00' : now()->toDateTimeString());

        $dob = LegacyValues::date($row->dob ?? null) ?? LegacyValues::date($form->dob ?? null);
        $studentId = $ctx->insert('students', [
            'user_id' => $userId,
            'matric_number' => $matric,
            'program_id' => $programId,
            'current_level_id' => $levelId,
            'entry_mode' => 'UTME',
            'mode_of_study' => 'DISTANCE',
            'admission_date' => $admissionDate,
            'status' => $status,
            'date_of_birth' => $dob,
            'gender' => LegacyValues::gender($row->gender ?? null) ?? LegacyValues::gender($form->gender ?? null),
            'nationality' => LegacyValues::text($row->nationality ?? null, 60) ?? 'Nigerian',
            'state_of_origin' => LegacyValues::text($row->state ?? null, 50),
            'lga_of_origin' => LegacyValues::text($form->lga ?? null, 100),
            'religion' => LegacyValues::text($form->religion ?? null, 30),
            'permanent_address' => LegacyValues::text($form->hometown_address ?? null, 65000),
            'contact_address' => LegacyValues::text($form->contact_address ?? null, 65000),
            'guardian_name' => LegacyValues::text($form->next_of_kin_name ?? $form->sponsor_name ?? null, 200),
            'guardian_phone' => LegacyValues::phone($form->next_of_kin_phone_number ?? $form->sponsor_phone_number ?? null),
            'guardian_email' => LegacyValues::email($form->next_of_kin_email ?? $form->sponsor_email ?? null),
            'guardian_address' => LegacyValues::text($form->next_of_kin_address ?? $form->sponsor_contact_address ?? null, 65000),
            'passport_photo' => LegacyValues::text($form->passport ?? null, 255),
            'imported_at' => now(),
        ]);

        $ctx->mapPut($table, $row->id, 'user', 'users', $userId);
        $ctx->mapPut($table, $row->id, 'student', 'students', $studentId);
        $ctx->count('student', 'created');
    }
}
