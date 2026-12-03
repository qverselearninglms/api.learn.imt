<?php

namespace App\Console\Commands;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleGradeItemMapping;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncGrade;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Models\User\Student;
use App\Modules\Result\Services\OfferingRecomputer;
use Illuminate\Console\Command;

/**
 * BACKEND_DEVIATIONS B13.3 — one offering with enrolled students, a lecturer and a Moodle course, so the
 * pull -> normalize -> approve -> publish flow can be exercised end to end. OPT-IN and idempotent
 * (never runs from a deploy or DatabaseSeeder). It does NOT call Moodle: it writes the mapping and
 * grade rows a pull would have stored (moodle_sync_courses id 999001, fake Moodle user ids), then
 * runs the normal recompute. Existing accounts (dean@/hod@/lecturer@/student@qhub.local, or
 * --dean=… --hod=… --lecturer=… --student=…) are attached if present.
 */
class SeedResultsDemo extends Command
{
    protected $signature = 'results:seed-demo {--major-program= : major_programs.id (default: first active)}
        {--dean=dean@qhub.local} {--hod=hod@qhub.local} {--lecturer=lecturer@qhub.local} {--student=student@qhub.local}
        {--force : required when APP_ENV=production}';

    protected $description = 'Seed one demo course offering (enrolled students, Moodle course, lecturer/HOD/dean links) for Results-from-Moodle testing';

    public function handle(OfferingRecomputer $recomputer): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Refusing to write demo data in production without --force.');

            return self::FAILURE;
        }

        $mp = $this->option('major-program') ? MajorProgram::query()->find($this->option('major-program')) : MajorProgram::query()->where('is_active', true)->orderBy('id')->first();
        if ($mp === null) {
            $this->error('No major program found.');

            return self::FAILURE;
        }
        $session = AcademicSession::query()->where('major_program_id', $mp->id)->orderByDesc('is_active')->orderByDesc('id')->first();
        $semester = $session !== null ? Semester::query()->where('academic_session_id', $session->id)->orderByDesc('is_active')->orderBy('id')->first() : null;
        $program = Program::query()->where('major_program_id', $mp->id)->orderBy('id')->first();
        if ($session === null || $semester === null || $program === null) {
            $this->error("Major program {$mp->id} needs an academic session, a semester and a program first.");

            return self::FAILURE;
        }
        $department = $program->department_id !== null ? Department::query()->find($program->department_id) : null;

        $course = Course::query()->firstOrCreate(['code' => 'DEMO101'], ['title' => 'Results Demo Course', 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL', 'owning_department_id' => $department?->id]);
        $offering = CourseOffering::query()->firstOrCreate(['course_id' => $course->id, 'semester_id' => $semester->id], ['academic_session_id' => $session->id]);
        $sync = MoodleSyncCourse::query()->firstOrCreate(['course_offering_id' => $offering->id], ['moodle_course_id' => 999001, 'moodle_short_name' => 'DEMO101', 'moodle_full_name' => 'Results Demo Course', 'sync_status' => 'SYNCED', 'sync_direction' => 'BIDIRECTIONAL']);

        // Gradebook: two CA items (10 + 20) and one exam (70), weights .1/.2/.7 -> 30 / 70.
        $items = [[901, 'Quiz 1', 'CA1', 'CA', 10, 0.1], [902, 'Assignment', 'CA2', 'CA', 20, 0.2], [903, 'Exam', 'EXAM1', 'EXAM', 70, 0.7]];
        foreach ($items as [$id, $name, $idn, $comp, $max, $w]) {
            MoodleGradeItemMapping::query()->updateOrCreate(['moodle_sync_course_id' => $sync->id, 'moodle_grade_item_id' => $id], ['item_name' => $name, 'item_idnumber' => $idn, 'grade_max' => $max, 'moodle_weight' => $w, 'component' => $comp, 'source' => 'IDNUMBER']);
        }

        $marks = [[8, 15, 56], [10, null, 35], [null, null, null], [19, 18, 61]];
        foreach ($marks as $i => $row) {
            $n = $i + 1;
            $user = User::query()->firstOrCreate(['email' => "demo.student{$n}@demo.local"], ['username' => "demo_student{$n}", 'first_name' => 'Demo', 'last_name' => "Student {$n}", 'password_hash' => bcrypt(bin2hex(random_bytes(8)))]);
            $this->grant($user, 'student', null);
            $student = Student::query()->firstOrCreate(['user_id' => $user->id], ['matric_number' => "DEMO/{$semester->id}/00{$n}", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now()]);
            StudentEnrollment::query()->firstOrCreate(['student_id' => $student->id, 'offering_id' => $offering->id], ['semester_id' => $semester->id, 'status' => 'ENROLLED']);
            $su = MoodleSyncUser::query()->firstOrCreate(['user_id' => $user->id], ['moodle_user_id' => 990000 + $n, 'moodle_username' => $user->username, 'moodle_role' => 'student', 'sync_direction' => 'BIDIRECTIONAL']);
            foreach ($items as $k => [$id, $name]) {
                if ($row[$k] !== null) {
                    MoodleSyncGrade::query()->updateOrCreate(['moodle_sync_course_id' => $sync->id, 'moodle_sync_user_id' => $su->id, 'moodle_grade_item_id' => $id], ['item_name' => $name, 'grade' => $row[$k], 'max_grade' => $items[$k][4], 'last_sync_at' => now()]);
                }
            }
        }

        // Attach the standard seed accounts, when they exist.
        if ($dean = User::query()->where('email', $this->option('dean'))->first()) {
            $this->grant($dean, 'dean', $mp->id);
            $department?->faculty?->update(['dean_user_id' => $dean->id]);
        }
        if ($hod = User::query()->where('email', $this->option('hod'))->first()) {
            $this->grant($hod, 'hod', $mp->id);
            $department?->update(['hod_user_id' => $hod->id]);
        }
        if ($lec = User::query()->where('email', $this->option('lecturer'))->first()) {
            $lecturer = Lecturer::query()->firstOrCreate(['user_id' => $lec->id], ['staff_number' => 'DEMO-L1', 'designation' => 'Lecturer', 'department_id' => $department?->id]);
            CourseOfferingLecturer::query()->firstOrCreate(['offering_id' => $offering->id, 'lecturer_id' => $lecturer->id], ['role' => 'primary']);
        }
        if ($stu = User::query()->where('email', $this->option('student'))->first()) {
            $student = Student::query()->firstOrCreate(['user_id' => $stu->id], ['matric_number' => 'DEMO/S/001', 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now()]);
            StudentEnrollment::query()->firstOrCreate(['student_id' => $student->id, 'offering_id' => $offering->id], ['semester_id' => $semester->id, 'status' => 'ENROLLED']);
        }

        $stats = $recomputer->run($offering->fresh(), true);
        $this->info("Demo offering {$offering->id} ({$course->code}) in semester {$semester->id}, major program {$mp->id}: ".json_encode($stats));
        $this->line('Pull it for real with POST /results/moodle/pull, or open /results/offerings/'.$offering->id.'/sheet.');

        return self::SUCCESS;
    }

    private function grant(User $user, string $role, ?int $majorProgramId): void
    {
        $roleId = Role::query()->where('name', $role)->value('id');
        if ($roleId !== null) {
            UserRole::query()->firstOrCreate(['user_id' => $user->id, 'role_id' => $roleId], ['major_program_id' => $majorProgramId]);
        }
    }
}
