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
use App\Models\Course\CourseOffering;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\LegacyMigration\Reconcile\MoodleEvidenceSource;
use App\Modules\LegacyMigration\Reconcile\OldPortalSource;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-26: migrated people compared across the old portal, the portal's
 * payments, Moodle and the portal; paid applicants become students, students
 * behind their Moodle level move up, old reg numbers are filled in.
 */
class OldPortalReconcileTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $sa;

    private Program $program;

    private AcademicSession $entry;

    private array $old = [];

    private array $moodle = [];

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'rc'.substr(md5(uniqid('', true)), 0, 8);
        $this->sa = $this->user("sa$u", 'super_admin');
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->entry = AcademicSession::query()->create(['name' => '2046/2047', 'start_date' => '2046-10-01', 'end_date' => '2047-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr('E'.$u, 0, 8), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);

        $this->mock(OldPortalSource::class, fn ($m) => $m->shouldReceive('people')->andReturnUsing(fn () => $this->old));
        $this->mock(MoodleEvidenceSource::class, fn ($m) => $m->shouldReceive('forUsers')->andReturnUsing(fn () => $this->moodle));
        $this->mock(MoodleSyncService::class, fn ($m) => $m->shouldReceive('pushUser')->andReturnNull());
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function oldRow(User $user, array $extra = []): void
    {
        $this->old[] = $extra + ['table' => 'application_payments', 'id' => $user->id + 900000, 'email' => strtolower($user->email), 'name' => $user->last_name,
            'regNumber' => null, 'admissionStatus' => 'ADMITTED', 'session' => '2046/2047', 'acceptance' => 'UNPAID', 'tuitionStatus' => 'UNPAID',
            'tuitionAmountPaid' => 0, 'denial' => null, 'status' => 'active'];
    }

    private function pay(User $user, string $category, float $amount, float $invoiceAmount): void
    {
        $fee = FeeType::query()->create(['name' => "$category {$this->u}".random_int(1, 99999), 'category' => $category, 'amount' => $invoiceAmount, 'is_active' => true]);
        $inv = Invoice::query()->create(['user_id' => $user->id, 'invoice_number' => 'RC-'.uniqid(), 'fee_type_id' => $fee->id, 'amount' => $invoiceAmount,
            'amount_paid' => 0, 'due_date' => now(), 'status' => 'PENDING', 'issued_by' => $this->sa->id]);
        Payment::query()->create(['invoice_id' => $inv->id, 'amount' => $amount, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => 'RC-'.uniqid(),
            'status' => 'COMPLETED', 'paid_at' => '2046-09-01 10:00:00', 'is_test_mode' => false]);
    }

    private function choose(User $user): void
    {
        DB::table('admission_program_choices')->insert(['user_id' => $user->id, 'session_id' => $this->entry->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function plan(): array
    {
        return collect($this->actingAs($this->sa, 'api')->getJson('/api/v1/system/legacy-migration/reconcile')->assertOk()->json('data.people'))->keyBy('userId')->all();
    }

    public function test_a_paid_applicant_becomes_a_student_and_keeps_the_old_reg_number(): void
    {
        $u = $this->u;
        $paid = $this->user("pd$u", 'applicant');
        $this->choose($paid);
        $this->pay($paid, 'ACCEPTANCE', 30000, 30000);
        $this->pay($paid, 'TUITION', 195000, 195000);
        $this->oldRow($paid, ['regNumber' => "OLD$u", 'acceptance' => 'FULLY_PAID', 'tuitionStatus' => 'FULLY_PAID']);

        $acceptanceOnly = $this->user("ac$u", 'applicant');
        $this->choose($acceptanceOnly);
        $this->pay($acceptanceOnly, 'ACCEPTANCE', 30000, 30000);
        $this->oldRow($acceptanceOnly, ['acceptance' => 'FULLY_PAID']);

        $oldOnly = $this->user("oo$u", 'applicant');
        $this->choose($oldOnly);
        $this->oldRow($oldOnly, ['acceptance' => 'FULLY_PAID', 'tuitionStatus' => 'FULLY_PAID']);

        $plan = $this->plan();
        $this->assertSame('CONVERT', $plan[$paid->id]['verdict']);
        $this->assertSame(100, $plan[$paid->id]['proposal']['levelNumber']);
        $this->assertSame($this->entry->id, $plan[$paid->id]['proposal']['entrySessionId']);
        $this->assertSame('STAYS_APPLICANT', $plan[$acceptanceOnly->id]['verdict']);
        $this->assertSame('NEEDS_ADMIN', $plan[$oldOnly->id]['verdict']);

        $res = $this->actingAs($this->sa, 'api')->postJson('/api/v1/system/legacy-migration/reconcile/apply', ['items' => [['userId' => $paid->id], ['userId' => $acceptanceOnly->id]]])
            ->assertOk()->json('data');
        $this->assertSame(1, $res['converted'], json_encode($res['errors']));

        $student = Student::query()->where('user_id', $paid->id)->first();
        $this->assertNotNull($student);
        $this->assertSame("OLD$u", $student->old_reg_number);
        $this->assertNotSame("OLD$u", $student->matric_number, 'a new matric in the portal format');
        $this->assertSame($this->entry->id, (int) $student->entry_session_id);
        $this->assertSame(100, (int) DB::table('levels')->where('id', $student->current_level_id)->value('numeric_value'));
        $this->assertTrue($paid->fresh()->hasAnyRole('student'));
        $this->assertFalse($paid->fresh()->hasAnyRole('applicant'));
        $this->assertFalse(Student::query()->where('user_id', $acceptanceOnly->id)->exists());
    }

    public function test_a_student_behind_their_moodle_level_moves_up_and_gets_the_old_reg_number(): void
    {
        $u = $this->u;
        $user = $this->user("st$u", 'student');
        $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE',
            'admission_date' => '2046-10-01', 'status' => 'ACTIVE', 'current_level_id' => Level::query()->where('numeric_value', 100)->value('id')]);
        $this->oldRow($user, ['regNumber' => "R$u", 'acceptance' => 'FULLY_PAID', 'tuitionStatus' => 'FULLY_PAID']);

        $semester = Semester::query()->create(['academic_session_id' => $this->entry->id, 'name' => 'First', 'start_date' => '2046-10-01', 'end_date' => '2047-02-28']);
        $course = Course::query()->create(['code' => substr('C2'.$u, 0, 15), 'title' => 'Two hundred', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL',
            'level_id' => Level::query()->where('numeric_value', 200)->value('id'), 'curriculum_semester' => 1]);
        $offering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->entry->id, 'semester_id' => $semester->id, 'status' => 'OPEN']);
        $moodleCourse = 800000 + random_int(1, 99999);
        MoodleSyncCourse::query()->create(['course_offering_id' => $offering->id, 'moodle_course_id' => $moodleCourse, 'moodle_short_name' => 'C2', 'moodle_full_name' => 'C2', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);
        $this->moodle = [$user->id => ['moodleUserId' => 77, 'lastAccess' => null, 'courses' => [['moodleCourseId' => $moodleCourse, 'name' => 'C2', 'grade' => 66.0]]]];

        $p = $this->plan()[$user->id];
        $this->assertSame('PLACE', $p['verdict']);
        $this->assertSame(200, $p['moodle']['level']);
        $this->assertTrue($p['oldRegWillFill']);

        $this->actingAs($this->sa, 'api')->postJson('/api/v1/system/legacy-migration/reconcile/apply', ['items' => [['userId' => $user->id]]])
            ->assertOk()->assertJsonPath('data.placed', 1);
        $student->refresh();
        $this->assertSame(200, (int) DB::table('levels')->where('id', $student->current_level_id)->value('numeric_value'));
        $this->assertSame("R$u", $student->old_reg_number);
    }

    public function test_only_admins_can_reconcile(): void
    {
        $this->actingAs($this->user('x'.$this->u, 'student'), 'api')->getJson('/api/v1/system/legacy-migration/reconcile')->assertForbidden();
    }
}
