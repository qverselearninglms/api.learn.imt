<?php

namespace Tests\Feature\LegacyMigration;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Payment\FeeType;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\LegacyMigration\Support\LegacyValues;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-29: the old portal's results ("2SM" read as first semester), a
 * result on a non-curriculum course code, curriculum-guess and LMS-reuse
 * registrations, and Credo payments whose payer id is an old users row.
 */
class HistoryRepairTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private int $n = 0;

    public function test_old_semester_codes_are_read(): void
    {
        $this->assertSame(1, LegacyValues::semester('1SM'));
        $this->assertSame(2, LegacyValues::semester('2SM'));
        $this->assertSame(2, LegacyValues::semester('second_semester'));
        $this->assertSame(1, LegacyValues::semester('1st Semester'));
    }

    public function test_preview_changes_nothing_and_apply_puts_history_in_place(): void
    {
        $this->u = $u = 'hr'.substr(md5(uniqid('', true)), 0, 6);
        DB::table('academic_sessions')->update(['is_active' => false]);
        $l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $base = now()->addYears(30);
        $y1 = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => $base, 'end_date' => $base->copy()->addMonths(11), 'is_active' => false]);
        $y2 = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => $base->copy()->addYear(), 'end_date' => $base->copy()->addYear()->addMonths(11), 'is_active' => false]);
        AcademicSession::query()->create(['name' => substr("C$u", 0, 20), 'start_date' => $base->copy()->addYears(2), 'end_date' => $base->copy()->addYears(2)->addMonths(11), 'is_active' => true]);
        $sem = fn (AcademicSession $y, int $i) => Semester::query()->create(['academic_session_id' => $y->id, 'name' => $i === 1 ? 'First' : 'Second',
            'start_date' => $y->start_date->copy()->addMonths(($i - 1) * 6), 'end_date' => $y->start_date->copy()->addMonths(($i - 1) * 6 + 5)]);
        [$y1s1, $y1s2, , $y2s2] = [$sem($y1, 1), $sem($y1, 2), $sem($y2, 1), $sem($y2, 2)];

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "Eco $u", 'code' => substr("E$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $course = fn (string $code, int $semester, bool $curriculum) => tap(Course::query()->create(['code' => $code, 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $l100->id, 'curriculum_semester' => $semester]),
            fn ($c) => $curriculum ? DB::table('program_courses')->insert(['program_id' => $program->id, 'course_id' => $c->id, 'is_required' => true]) : null);
        $tag = strtoupper(substr($u, 2, 4));
        $curr113 = $course("ESUT-X$tag 113", 1, true);
        $old113 = $course("X$tag 113", 1, false);
        $b104 = $course("X$tag 104", 2, true);
        $orientation = $course("ODL$tag 001", 1, true);

        $user = User::query()->create(['email' => "{$u}s@test.local", 'username' => "{$u}s", 'first_name' => 'Ada', 'last_name' => 'Obi', 'password_hash' => bcrypt('x')]);
        $s = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME',
            'admission_date' => now(), 'status' => 'ACTIVE', 'current_level_id' => $l100->id, 'entry_session_id' => $y1->id]);
        $admin = User::query()->create(['email' => "{$u}a@test.local", 'username' => "{$u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);

        $grade = function (Course $c, Semester $sem, string $oldSemester) use ($s) {
            $rid = random_int(10_000_000, 99_999_999);
            DB::table('legacy_archive_rows')->insert(['legacy_table' => 'student_results', 'legacy_id' => (string) $rid, 'row_hash' => str_repeat('c', 64), 'data' => json_encode(['semester' => $oldSemester])]);

            return DB::table('grades')->insertGetId(['student_id' => $s->id, 'course_id' => $c->id, 'semester_id' => $sem->id, 'total_score' => 70, 'grade_point' => 5,
                'status' => 'PUBLISHED', 'source' => 'MANUAL', 'flags' => json_encode(['legacyResultId' => $rid]), 'created_at' => now(), 'updated_at' => now()]);
        };
        $g113 = $grade($old113, $y1s1, '1SM');
        $g104 = $grade($b104, $y1s1, '2SM');   // as the import left it

        $reg = function (Course $c, Semester $sem, ?string $source) use ($s) {
            $o = DB::table('course_offerings')->where('course_id', $c->id)->where('semester_id', $sem->id)->value('id')
                ?? DB::table('course_offerings')->insertGetId(['course_id' => $c->id, 'academic_session_id' => $sem->academic_session_id, 'semester_id' => $sem->id, 'status' => 'CLOSED', 'created_at' => now(), 'updated_at' => now()]);

            return DB::table('student_enrollments')->insertGetId(['student_id' => $s->id, 'offering_id' => $o, 'semester_id' => $sem->id, 'status' => 'ENROLLED', 'source' => $source, 'enrolled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        };
        $guess = $reg($orientation, $y1s1, 'HISTORY');
        $wrongSem = $reg($b104, $y1s1, 'HISTORY');
        $reused = $reg($b104, $y2s2, null);

        $fee = FeeType::query()->create(['name' => "Tuition $u", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL', 'session_id' => $y1->id]);
        $oldId = (string) random_int(10_000_000, 99_999_999);
        DB::table('legacy_archive_rows')->insert(['legacy_table' => 'users', 'legacy_id' => $oldId, 'row_hash' => str_repeat('d', 64), 'data' => json_encode(['created_at' => $base->copy()->subMonth()->toDateTimeString()])]);
        DB::table('legacy_id_map')->insert(['legacy_table' => 'users', 'legacy_id' => $oldId, 'entity' => 'user', 'new_table' => 'users', 'new_id' => $user->id]);
        $pay = fn (string $ref, $date) => DB::table('legacy_credo_payments')->insertGetId(['source_table' => 'payment_logs', 'legacy_id' => random_int(10_000_000, 99_999_999),
            'legacy_user_id' => $oldId, 'payment_type' => 'tuition', 'fee_category' => 'TUITION', 'amount' => 97500, 'reference' => $ref, 'status' => 'successful', 'import_status' => 'NO_PERSON', 'legacy_created_at' => $date]);
        $good = $pay("R{$u}OK", $base->copy()->addMonth());
        $before = $pay("R{$u}OLD", $base->copy()->subYear());

        $preview = $this->actingAs($admin, 'api')->getJson('/api/v1/system/legacy-migration/history-repair')->assertOk()->json('data');
        $this->assertFalse($preview['applied']);
        $mine = collect($preview['students'])->firstWhere('studentId', $s->id);
        $this->assertNotNull($mine, 'the student is in the preview');
        $this->assertSame($y1s1->id, (int) DB::table('grades')->where('id', $g104)->value('semester_id'), 'preview: rolled back');
        $this->assertTrue(DB::table('student_enrollments')->where('id', $guess)->exists());

        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/history-repair')->assertOk()->assertJsonPath('data.applied', true);

        $this->assertSame($y1s2->id, (int) DB::table('grades')->where('id', $g104)->value('semester_id'), '2SM -> second semester');
        $this->assertSame($curr113->id, (int) DB::table('grades')->where('id', $g113)->value('course_id'), 'X 113 -> the curriculum ESUT-X 113');
        foreach ([$guess, $wrongSem, $reused] as $id) {
            $this->assertFalse(DB::table('student_enrollments')->where('id', $id)->exists(), "registration $id removed");
        }
        $regs = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')->where('e.student_id', $s->id)
            ->get(['o.course_id', 'e.semester_id', 'e.source'])->map(fn ($r) => "{$r->course_id}:{$r->semester_id}:{$r->source}")->sort()->values()->all();
        $this->assertEqualsCanonicalizing(["{$curr113->id}:{$y1s1->id}:HISTORY", "{$b104->id}:{$y1s2->id}:HISTORY"], $regs);

        $this->assertSame('IMPORTED', DB::table('legacy_credo_payments')->where('id', $good)->value('import_status'));
        $this->assertSame('NO_PERSON', DB::table('legacy_credo_payments')->where('id', $before)->value('import_status'), 'paid before that old users row existed: someone else');
        $this->assertTrue(DB::table('invoices')->where('user_id', $user->id)->where('fee_type_id', $fee->id)->exists());
        $this->assertEquals(5.0, (float) DB::table('students')->where('id', $s->id)->value('current_cgpa'));
    }

    public function test_a_second_account_is_merged_as_history(): void
    {
        $u = 'mg'.substr(md5(uniqid('', true)), 0, 6);
        $mk = fn (string $s) => User::query()->create(['email' => "{$u}{$s}@test.local", 'username' => "{$u}{$s}", 'first_name' => 'M', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        [$main, $old, $admin] = [$mk('m'), $mk('o'), $mk('a')];
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $fee = FeeType::query()->create(['name' => "App $u", 'category' => 'APPLICATION', 'amount' => 10000, 'is_active' => true, 'student_type' => 'ALL']);
        $inv = DB::table('invoices')->insertGetId(['user_id' => $old->id, 'invoice_number' => "INV-$u", 'fee_type_id' => $fee->id, 'amount' => 10000, 'amount_paid' => 10000,
            'due_date' => now(), 'status' => 'PAID', 'issued_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($admin, 'api')->postJson('/api/v1/system/legacy-migration/accounts/merge', ['fromUserId' => $old->id, 'intoUserId' => $main->id])
            ->assertOk()->assertJsonPath('data.invoicesMoved', 1);
        $this->assertSame($main->id, (int) DB::table('invoices')->where('id', $inv)->value('user_id'));
        $this->assertNotNull(DB::table('users')->where('id', $old->id)->value('deleted_at'));
    }
}
