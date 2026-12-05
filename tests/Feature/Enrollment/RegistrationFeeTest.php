<?php

namespace Tests\Feature\Enrollment;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Enrollment\Services\RegistrationFeeService;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 2026-12-05 (Digital Orientation): a REGISTRATION fee is paid before a
 * student can register; paying it registers their compulsory courses.
 */
class RegistrationFeeTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private Semester $semester;

    private Program $program;

    private CourseOffering $compulsory;

    private CourseOffering $elective;

    private User $user;

    private Student $student;

    private int $feeTypeId;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->u = $u = 'rf'.substr(md5(uniqid('', true)), 0, 8);

        $major = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(5), 'is_active' => true, 'major_program_id' => $major->id]);
        $this->semester = Semester::query()->create(['academic_session_id' => $session->id, 'name' => 'First', 'start_date' => now()->subMonth(), 'end_date' => now()->addMonths(5), 'is_active' => true]);
        $this->program = Program::query()->create(['department_id' => null, 'major_program_id' => $major->id, 'program_category' => 'CERTIFICATE', 'name' => "Orientation $u", 'code' => substr("O$u", 0, 20), 'degree_type' => 'Cert', 'duration_years' => 1, 'min_credit_units' => 0]);
        $this->compulsory = $this->offering('c', true);
        $this->elective = $this->offering('e', false);

        $this->user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->user->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $this->student = Student::query()->create(['user_id' => $this->user->id, 'matric_number' => "M$u", 'program_id' => $this->program->id, 'current_level_id' => null, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE']);

        $this->feeTypeId = (int) DB::table('fee_types')->insertGetId(['name' => "Course Registration $u", 'category' => 'REGISTRATION', 'amount' => 5000, 'is_active' => true, 'is_mandatory' => true, 'student_type' => 'ALL', 'session_id' => $session->id, 'program_id' => $this->program->id, 'major_program_id' => $major->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function offering(string $tag, bool $required): CourseOffering
    {
        $course = Course::query()->create(['code' => substr("C$tag{$this->u}", 0, 15), 'title' => "Course $tag", 'credit_units' => 0, 'course_type' => 'GENERAL', 'level_id' => DB::table('levels')->value('id')]);
        ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course->id, 'is_required' => $required]);

        return CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->semester->academic_session_id, 'semester_id' => $this->semester->id, 'status' => 'OPEN']);
    }

    private function register(User $as, CourseOffering $offering)
    {
        return $this->actingAs($as, 'api')->postJson('/api/v1/enrollments', ['studentId' => $this->student->id, 'offeringId' => $offering->id, 'semesterId' => $this->semester->id]);
    }

    private function invoice(): Invoice
    {
        return app(RegistrationFeeService::class)->invoiceFor($this->student, $this->semester->academic_session_id);
    }

    private function enrolledOfferingIds(): array
    {
        return StudentEnrollment::query()->where('student_id', $this->student->id)->where('status', 'ENROLLED')->pluck('offering_id')->sort()->values()->all();
    }

    public function test_a_student_cannot_register_until_the_fee_is_paid(): void
    {
        $this->register($this->user, $this->compulsory)->assertStatus(402)->assertJsonPath('code', 'REGISTRATION_FEE_UNPAID');
        $this->assertSame([], $this->enrolledOfferingIds());

        $gate = $this->actingAs($this->user, 'api')->getJson('/api/v1/me/registration-context')->assertOk()->json('data.gate');
        $this->assertFalse($gate['can_register']);
        $this->assertSame('REGISTRATION_FEE_UNPAID', $gate['blockers'][0]['code']);
        $this->assertSame($this->invoice()->id, $gate['blockers'][0]['invoices'][0]['id']);
        $this->assertSame('5000.00', $gate['blockers'][0]['invoices'][0]['balance']);
    }

    public function test_paying_the_fee_registers_the_compulsory_courses(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['status' => 'PAID', 'amount_paid' => 5000]);

        $registered = app(RegistrationFeeService::class)->onInvoiceSettled($invoice->fresh());

        $this->assertSame([$this->compulsory->id], $registered);
        $this->assertSame([$this->compulsory->id], $this->enrolledOfferingIds(), 'the compulsory course, not the elective');
        // The elective can now be registered by the student themselves.
        $this->register($this->user, $this->elective)->assertCreated();
        $this->actingAs($this->user, 'api')->getJson('/api/v1/me/registration-context')->assertOk()->assertJsonPath('data.gate.can_register', true);
    }

    public function test_a_waived_fee_registers_them_too(): void
    {
        $admin = User::query()->where('id', '!=', $this->user->id)->first();
        app(PaymentService::class)->waiveInvoice($this->invoice(), 'Scholarship', (int) $admin->id);

        $this->assertSame([$this->compulsory->id], $this->enrolledOfferingIds());
    }

    public function test_an_admin_can_still_enrol_the_student(): void
    {
        $admin = User::query()->create(['email' => "a{$this->u}@test.local", 'username' => "a{$this->u}", 'first_name' => 'Admin', 'last_name' => $this->u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $this->register($admin, $this->compulsory)->assertCreated();
    }

    public function test_another_category_does_not_gate_registration(): void
    {
        DB::table('fee_types')->where('id', $this->feeTypeId)->update(['category' => 'OTHER']);

        $this->register($this->user, $this->compulsory)->assertCreated();
    }
}
