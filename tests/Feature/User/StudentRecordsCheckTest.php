<?php

namespace Tests\Feature\User;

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
use App\Models\Course\CourseOffering;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Progression\StudentSessionStanding;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-28: every student's records, session by session from their
 * admission session: session record at the expected level, registrations,
 * grades, fees (application and acceptance once, tuition each session).
 * A session with nothing at all is a GAP for an admin to decide.
 */
class StudentRecordsCheckTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private MajorProgram $mp;

    private Program $program;

    private AcademicSession $y1;

    private AcademicSession $y2;

    private Level $l100;

    private Level $l200;

    private User $admin;

    /** @var array<string, FeeType> */
    private array $fees = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $u = 'rc'.substr(md5(uniqid('', true)), 0, 6);
        $this->l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $this->l200 = Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->y1 = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => now()->subMonths(23), 'end_date' => now()->subMonths(12), 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $this->y2 = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => now()->subMonths(11), 'end_date' => now()->addMonth(), 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->mp->id, 'name' => "Eco $u", 'code' => substr("E$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        foreach (['APPLICATION', 'ACCEPTANCE', 'TUITION'] as $c) {
            $this->fees[$c] = FeeType::query()->create(['name' => "$c $u", 'category' => $c, 'amount' => 1000, 'is_active' => true, 'student_type' => 'ALL']);
        }
        $this->admin = User::query()->create(['email' => "{$u}a@test.local", 'username' => "{$u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);
    }

    private function student(Level $level): Student
    {
        $this->n++;
        $user = User::query()->create(['email' => "{$this->u}{$this->n}@test.local", 'username' => "{$this->u}{$this->n}", 'first_name' => 'S', 'last_name' => "N{$this->n}", 'password_hash' => bcrypt('x')]);

        return Student::query()->create(['user_id' => $user->id, 'matric_number' => "M{$this->u}{$this->n}", 'program_id' => $this->program->id, 'entry_mode' => 'UTME',
            'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE', 'current_level_id' => $level->id, 'entry_session_id' => $this->y1->id]);
    }

    private function pay(Student $s, string $category, ?AcademicSession $session): void
    {
        Invoice::query()->create(['user_id' => $s->user_id, 'student_id' => $s->id, 'invoice_number' => "INV-{$this->u}-".(++$this->n), 'fee_type_id' => $this->fees[$category]->id,
            'session_id' => $session?->id, 'amount' => 1000, 'amount_paid' => 1000, 'due_date' => now(), 'status' => 'PAID', 'issued_by' => $this->admin->id]);
    }

    private function registerAndGrade(Student $s, AcademicSession $session, Level $level, bool $graded): void
    {
        $sem = Semester::query()->firstOrCreate(['academic_session_id' => $session->id, 'name' => 'First'], ['start_date' => $session->start_date, 'end_date' => $session->start_date->copy()->addMonths(5)]);
        $course = Course::query()->create(['code' => substr("C{$level->numeric_value}{$this->u}".(++$this->n), 0, 15), 'title' => 'C', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $level->id, 'curriculum_semester' => 1]);
        $o = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $session->id, 'semester_id' => $sem->id, 'status' => 'OPEN']);
        StudentEnrollment::query()->create(['student_id' => $s->id, 'offering_id' => $o->id, 'semester_id' => $sem->id, 'status' => 'ENROLLED', 'enrolled_at' => now()]);
        if ($graded) {
            DB::table('grades')->insert(['student_id' => $s->id, 'course_id' => $course->id, 'semester_id' => $sem->id, 'total_score' => 70, 'grade_point' => 5, 'status' => 'PUBLISHED', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function check(): array
    {
        return collect($this->actingAs($this->admin, 'api')->getJson("/api/v1/users/students/records-check?upToSessionId={$this->y2->id}&majorProgramId={$this->mp->id}")
            ->assertOk()->json('data.students'))->keyBy('studentId')->all();
    }

    public function test_complete_records_are_ready_and_gaps_and_missing_fees_are_flagged(): void
    {
        $good = $this->student($this->l200);
        foreach ([[$this->y1, $this->l100], [$this->y2, $this->l200]] as [$session, $level]) {
            StudentSessionStanding::query()->create(['student_id' => $good->id, 'academic_session_id' => $session->id, 'program_id' => $this->program->id, 'level_id' => $level->id,
                'registration_status' => 'REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN']);
            $this->registerAndGrade($good, $session, $level, $session->is($this->y1));
            $this->pay($good, 'TUITION', $session);
        }
        $this->pay($good, 'APPLICATION', $this->y1);
        $this->pay($good, 'ACCEPTANCE', $this->y1);

        $gap = $this->student($this->l100);
        $later = $this->student($this->l100);
        $y3 = AcademicSession::query()->create(['name' => substr("C{$this->u}", 0, 20), 'start_date' => now()->addMonths(2), 'end_date' => now()->addMonths(13), 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $later->update(['entry_session_id' => $y3->id]);

        $rows = $this->check();
        $this->assertTrue($rows[$good->id]['ready'], json_encode($rows[$good->id]['flags']));
        $this->assertContains('GRADING_IN_PROGRESS', array_column($rows[$good->id]['flags'], 'code'), 'the latest session is still being graded: a note, not a blocker');

        $this->assertArrayNotHasKey($later->id, $rows, 'admitted after the session checked: not listed');
        $codes = array_column($rows[$gap->id]['flags'], 'code');
        $this->assertFalse($rows[$gap->id]['ready']);
        $this->assertContains('GAP', $codes);
        $this->assertContains('NO_APPLICATION_FEE', $codes);
    }

    public function test_set_records_adds_missing_session_records_and_the_level(): void
    {
        $s = $this->student($this->l100);
        foreach ([$this->y1, $this->y2] as $session) {
            $this->registerAndGrade($s, $session, $session->is($this->y1) ? $this->l100 : $this->l200, true);
            $this->pay($s, 'TUITION', $session);
        }
        $this->pay($s, 'APPLICATION', $this->y1);
        $this->pay($s, 'ACCEPTANCE', $this->y1);

        $codes = array_column($this->check()[$s->id]['flags'], 'code');
        $this->assertContains('MISSING_RECORD', $codes);
        $this->assertContains('CURRENT_LEVEL', $codes);

        $this->actingAs($this->admin, 'api')->postJson('/api/v1/users/students/records-check/fix', ['action' => 'set_records', 'studentIds' => [$s->id], 'upToSessionId' => $this->y2->id])->assertOk();

        $this->assertSame($this->l200->id, (int) $s->fresh()->current_level_id);
        $this->assertSame($this->l100->id, (int) StudentSessionStanding::query()->where('student_id', $s->id)->where('academic_session_id', $this->y1->id)->value('level_id'));
        $this->assertTrue($this->check()[$s->id]['ready']);
    }

    public function test_an_invoice_below_the_fee_price_is_flagged_and_corrected(): void
    {
        $s = $this->student($this->l100);
        // Made when the price was half; paid in two halves since.
        Invoice::query()->create(['user_id' => $s->user_id, 'student_id' => $s->id, 'invoice_number' => "INV-{$this->u}-half", 'fee_type_id' => $this->fees['TUITION']->id,
            'session_id' => $this->y2->id, 'amount' => 500, 'amount_paid' => 1000, 'due_date' => now(), 'status' => 'PAID', 'issued_by' => $this->admin->id]);

        $row = $this->check()[$s->id];
        $this->assertContains('INVOICE_BELOW_PRICE', array_column($row['flags'], 'code'));

        $this->actingAs($this->admin, 'api')->postJson('/api/v1/users/students/records-check/fix', ['action' => 'correct_invoices', 'studentIds' => [$s->id], 'upToSessionId' => $this->y2->id])->assertOk();
        $inv = Invoice::query()->where('invoice_number', "INV-{$this->u}-half")->firstOrFail();
        $this->assertSame([1000.0, 'PAID'], [(float) $inv->amount, $inv->status]);
        $this->assertNotContains('INVOICE_BELOW_PRICE', array_column($this->check()[$s->id]['flags'], 'code'));
    }

    public function test_a_past_session_with_no_records_is_built_from_the_curriculum(): void
    {
        $s = $this->student($this->l200);
        $this->registerAndGrade($s, $this->y2, $this->l200, false);
        $first = Semester::query()->create(['academic_session_id' => $this->y1->id, 'name' => 'First', 'start_date' => $this->y1->start_date, 'end_date' => $this->y1->start_date->copy()->addMonths(5)]);
        $second = Semester::query()->create(['academic_session_id' => $this->y1->id, 'name' => 'Second', 'start_date' => $this->y1->start_date->copy()->addMonths(6), 'end_date' => $this->y1->end_date]);
        $made = [];
        foreach ([[1, true], [2, true], [1, false]] as [$term, $required]) {
            $c = Course::query()->create(['code' => substr("H{$term}{$this->u}".(++$this->n), 0, 15), 'title' => 'H', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->l100->id, 'curriculum_semester' => $term]);
            DB::table('program_courses')->insert(['program_id' => $this->program->id, 'course_id' => $c->id, 'is_required' => $required]);
            $made[] = $c;
        }
        $this->assertContains('GAP', array_column($this->check()[$s->id]['flags'], 'code'));

        $this->actingAs($this->admin, 'api')->postJson('/api/v1/users/students/records-check/fix', ['action' => 'build_from_curriculum', 'studentIds' => [$s->id], 'upToSessionId' => $this->y2->id])->assertOk();

        $regs = StudentEnrollment::query()->where('student_id', $s->id)->whereIn('semester_id', [$first->id, $second->id])->get();
        $this->assertCount(2, $regs, 'compulsory courses only, each in its own semester');
        $this->assertSame(['HISTORY'], $regs->pluck('source')->unique()->values()->all());
        $this->assertSame($this->l100->id, (int) StudentSessionStanding::query()->where('student_id', $s->id)->where('academic_session_id', $this->y1->id)->value('level_id'));
        $this->assertNotContains('GAP', array_column($this->check()[$s->id]['flags'], 'code'));
    }
}
