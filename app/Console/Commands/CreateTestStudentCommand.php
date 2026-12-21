<?php

namespace App\Console\Commands;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Fee\Services\FeeGeneratorService;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A ready-to-use student account for testing (2026-12-10): no application,
 * profile complete, enrolled in every course offering of the active
 * session(s), and every fee invoice WAIVED (not paid) so no fake money
 * appears in finance reports. Re-running repairs it: new offerings are
 * enrolled and new invoices waived. --remove switches it off (see remove()).
 *
 * --roles (2026-12-21) also makes the same account a tutor and/or an admin,
 * so one login can switch between the student, tutor and admin views (the
 * portal's role switcher). A tutor is assigned to a few active courses as
 * an "assistant" so the tutor pages have real classes to show.
 */
final class CreateTestStudentCommand extends Command
{
    protected $signature = 'qhub:test-student
        {email : login email for the test student}
        {--programme= : programme code to place the student in (default: the first programme with an active session)}
        {--password-env= : read the password from this environment variable instead of generating one}
        {--roles=student : comma-separated roles for this one account: student is always included; add tutor, admin, staff, hod, dean, bursary, director or super_admin}
        {--tutor-courses= : with tutor: comma-separated course codes to assign (default: up to 3 active courses, preferring ones whose AI materials are ready)}
        {--remove : switch the test student off: remove from all courses and block login}';

    protected $description = 'Create (or repair) a test student with fees waived and enrolled in every active course offering; --remove switches it off.';

    private const MATRIC_PREFIX = 'TEST/';
    /** Roles this command may grant (and take away again when re-run without them). */
    private const EXTRA_ROLES = ['tutor', 'admin', 'staff', 'hod', 'dean', 'bursary', 'director', 'super_admin'];

    public function handle(FeeGeneratorService $fees, PaymentService $payments): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $existing = User::query()->where('email', $email)->first();
        $existingStudent = $existing ? Student::query()->where('user_id', $existing->id)->first() : null;

        // Never touch a real student by accident: only accounts this command made carry the TEST/ matric.
        if ($existingStudent && !str_starts_with((string) $existingStudent->matric_number, self::MATRIC_PREFIX)) {
            $this->error('That email belongs to a real student (matric '.$existingStudent->matric_number.'). Nothing was changed.');
            return self::FAILURE;
        }
        if ($existing && !$existingStudent && !$this->option('remove')) {
            $this->error('That email is already used by a non-student account. Use a different email.');
            return self::FAILURE;
        }

        if ($this->option('remove')) return $this->remove($existing);

        $extraRoles = array_values(array_diff(array_filter(array_map(fn ($r) => strtolower(trim($r)), explode(',', (string) $this->option('roles')))), ['student']));
        if ($unknown = array_diff($extraRoles, self::EXTRA_ROLES)) {
            $this->error('Unknown role(s): '.implode(', ', $unknown).'. Use: student, '.implode(', ', self::EXTRA_ROLES).'.');
            return self::FAILURE;
        }

        $program = $this->program();
        if (!$program) {
            $this->error('No programme with an active session was found'.($this->option('programme') ? ' for code '.$this->option('programme') : '').'.');
            return self::FAILURE;
        }
        $levelId = $program->entry_level_id ?? DB::table('levels')->orderBy('numeric_value')->value('id');
        $actorId = (int) (DB::table('users as u')->join('user_roles as ur', 'ur.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('r.name', 'super_admin')->orderBy('u.id')->value('u.id') ?? 0);

        $password = null;
        if ($this->option('password-env') !== null) {
            $password = (string) getenv((string) $this->option('password-env'));
            if (strlen($password) < 8) { $this->error('The password in '.$this->option('password-env').' is missing or shorter than 8 characters.'); return self::FAILURE; }
        } elseif (!$existing) {
            $password = 'Test-'.Str::random(10).'9';
        }

        $user = DB::transaction(function () use ($existing, $email, $password, $program, $levelId) {
            $user = $existing ?? new User();
            $user->forceFill(array_filter([
                'email' => $email,
                'username' => $existing?->username ?? Str::before($email, '@').'-'.Str::lower(Str::random(4)),
                'first_name' => 'Test', 'last_name' => 'Student', 'phone_number' => '08000000000',
                'avatar' => $existing?->avatar ?? rtrim((string) config('app.frontend_url'), '/').'/icon.png',
                'is_active' => true, 'is_verified' => true, 'must_reset_password' => false,
                'password_hash' => $password !== null ? Hash::make($password) : null,
            ], fn ($v) => $v !== null))->save();

            $roleId = Role::query()->where('name', 'student')->value('id');
            DB::table('user_roles')->updateOrInsert(['user_id' => $user->id, 'role_id' => $roleId], []);

            Student::query()->updateOrCreate(['user_id' => $user->id], [
                'matric_number' => self::MATRIC_PREFIX.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
                'program_id' => $program->id, 'current_level_id' => $levelId,
                'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE', 'admission_date' => now()->startOfDay(), 'status' => 'ACTIVE',
                'date_of_birth' => '2000-01-01', 'gender' => 'MALE', 'nationality' => 'Nigerian',
                'state_of_origin' => 'Enugu', 'lga_of_origin' => 'Enugu North',
                'permanent_address' => 'Test account - not a real student', 'contact_address' => 'Test account - not a real student',
                'guardian_name' => 'Test Guardian', 'guardian_phone' => '08000000001', 'guardian_address' => 'Test account',
                'passport_photo' => rtrim((string) config('app.frontend_url'), '/').'/icon.png',
            ]);

            return $user;
        });
        $student = Student::query()->where('user_id', $user->id)->firstOrFail();

        // Every course offering of every active session (all programmes), so any course can be tested.
        $activeSessions = DB::table('academic_sessions')->where('is_active', true)->pluck('id');
        $offerings = DB::table('course_offerings')->whereIn('academic_session_id', $activeSessions)
            ->whereNotIn('status', ['CANCELLED'])->whereNotNull('semester_id')->get(['id', 'semester_id']);
        $enrolled = 0;
        foreach ($offerings->chunk(500) as $chunk) {
            $enrolled += DB::table('student_enrollments')->insertOrIgnore($chunk->map(fn ($o) => [
                'student_id' => $student->id, 'offering_id' => $o->id, 'semester_id' => $o->semester_id, 'status' => 'ENROLLED', 'enrolled_at' => now(),
            ])->all());
        }
        DB::table('student_enrollments')->where('student_id', $student->id)->where('status', '!=', 'ENROLLED')->update(['status' => 'ENROLLED', 'dropped_at' => null]);

        // Create whatever invoices this student would be billed, then waive them all.
        $fees->resolveForUser($user);
        $waived = 0;
        foreach (Invoice::query()->where('user_id', $user->id)->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])->get() as $invoice) {
            $payments->waiveInvoice($invoice, 'Test account (qhub:test-student) - not a real student', $actorId ?: $user->id);
            $waived++;
        }

        $tutorCourses = $this->syncExtraRoles($user, $extraRoles, $program);

        $this->info($existing ? 'Test student repaired.' : 'Test student created.');
        $this->line('Email:      '.$email);
        if ($password !== null && $this->option('password-env') === null) $this->line('Password:   '.$password.'   (shown once - change it after logging in if you like)');
        elseif ($password === null) $this->line('Password:   unchanged');
        $this->line('Matric:     '.$student->matric_number);
        $this->line('Programme:  '.$program->code.' - '.$program->name);
        $this->line('Courses:    '.$offerings->count().' active offerings ('.$enrolled.' newly enrolled)');
        $this->line('Fees:       '.$waived.' invoice(s) waived; nothing owed');
        $this->line('Roles:      student'.($extraRoles ? ', '.implode(', ', $extraRoles).'  (switch between them from the account menu)' : ''));
        if ($tutorCourses !== null) $this->line('Tutor of:   '.($tutorCourses ?: 'no active courses found'));
        $this->line('Remove it later with: php artisan qhub:test-student '.$email.' --remove');

        return self::SUCCESS;
    }

    /**
     * Give exactly the requested extra roles (removing ones this command gave
     * before), and for tutor a lecturer record assigned to a few courses.
     *
     * @return ?string the tutor's course codes, or null when not a tutor
     */
    private function syncExtraRoles(User $user, array $extraRoles, Program $program): ?string
    {
        foreach ($extraRoles as $name) {
            // A school whose database has never used a role yet gets it created rather than silently skipped.
            DB::table('roles')->insertOrIgnore(['name' => $name, 'description' => ucfirst(str_replace('_', ' ', $name)).' role']);
        }
        $roleIds = DB::table('roles')->whereIn('name', self::EXTRA_ROLES)->pluck('id', 'name');
        foreach (self::EXTRA_ROLES as $name) {
            if (!isset($roleIds[$name])) continue;
            if (in_array($name, $extraRoles, true)) DB::table('user_roles')->updateOrInsert(['user_id' => $user->id, 'role_id' => $roleIds[$name]], []);
            else DB::table('user_roles')->where('user_id', $user->id)->where('role_id', $roleIds[$name])->delete();
        }
        $lecturerId = DB::table('lecturers')->where('user_id', $user->id)->value('id');
        if (!in_array('tutor', $extraRoles, true)) {
            if ($lecturerId) DB::table('course_offering_lecturers')->where('lecturer_id', $lecturerId)->delete();
            return null;
        }
        if (!$lecturerId) {
            $lecturerId = DB::table('lecturers')->insertGetId(['user_id' => $user->id, 'staff_number' => 'TEST-'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
                'department_id' => DB::table('programs')->where('id', $program->id)->value('department_id'), 'designation' => 'Test tutor (not a real lecturer)', 'created_at' => now(), 'updated_at' => now()]);
        }
        $sessions = DB::table('academic_sessions')->where('is_active', true)->pluck('id');
        $codes = array_filter(array_map('trim', explode(',', (string) $this->option('tutor-courses'))));
        $offerings = DB::table('course_offerings as o')->join('courses as c', 'c.id', '=', 'o.course_id')->whereIn('o.academic_session_id', $sessions)->whereNotIn('o.status', ['CANCELLED'])
            ->when($codes, fn ($q) => $q->whereIn('c.code', $codes))
            ->orderByRaw('EXISTS (SELECT 1 FROM ai_documents d WHERE d.course_offering_id = o.id AND d.status = ?) DESC', ['READY'])->orderBy('o.id')
            ->limit($codes ? 50 : 3)->get(['o.id', 'c.code']);
        DB::table('course_offering_lecturers')->where('lecturer_id', $lecturerId)->whereNotIn('offering_id', $offerings->pluck('id'))->delete();
        foreach ($offerings as $o) DB::table('course_offering_lecturers')->insertOrIgnore(['offering_id' => $o->id, 'lecturer_id' => $lecturerId, 'role' => 'assistant', 'created_at' => now()]);

        return $offerings->pluck('code')->unique()->implode(', ');
    }

    private function program(): ?Program
    {
        $active = AcademicSession::query()->where('is_active', true)->get(['major_program_id']);
        $shared = $active->contains(fn ($s) => $s->major_program_id === null);
        $mpIds = $active->pluck('major_program_id')->filter()->all();

        return Program::query()
            ->when($this->option('programme'), fn ($q, $code) => $q->where('code', $code))
            ->when(!$shared, fn ($q) => $q->whereIn('major_program_id', $mpIds))
            ->orderBy('id')->first();
    }

    /**
     * Audit logs reference the user, and audit history is never deleted, so
     * "remove" switches the account off instead: it leaves every class list,
     * is marked WITHDRAWN and can no longer log in. Re-running the command
     * without --remove turns it back on.
     */
    private function remove(?User $user): int
    {
        if (!$user) { $this->info('No such account; nothing to remove.'); return self::SUCCESS; }
        DB::transaction(function () use ($user) {
            $studentId = DB::table('students')->where('user_id', $user->id)->value('id');
            if ($studentId) {
                DB::table('student_enrollments')->where('student_id', $studentId)->delete();
                DB::table('students')->where('id', $studentId)->update(['status' => 'WITHDRAWN', 'updated_at' => now()]);
            }
            $lecturerId = DB::table('lecturers')->where('user_id', $user->id)->value('id');
            if ($lecturerId) DB::table('course_offering_lecturers')->where('lecturer_id', $lecturerId)->delete();
            DB::table('user_roles')->where('user_id', $user->id)->whereIn('role_id', DB::table('roles')->whereIn('name', self::EXTRA_ROLES)->pluck('id'))->delete();
            DB::table('users')->where('id', $user->id)->update(['is_active' => false, 'updated_at' => now()]);
        });
        $this->info('Test student '.$user->email.' switched off: removed from all courses and cannot log in.');
        return self::SUCCESS;
    }
}
