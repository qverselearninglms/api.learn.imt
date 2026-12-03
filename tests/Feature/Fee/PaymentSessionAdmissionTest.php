<?php

namespace Tests\Feature\Fee;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-25: only an applicant's (no student record yet) application,
 * acceptance and tuition fees belong to the session they are admitted into
 * (an application fee paid in October is for the January session). A
 * student paying now pays into the active session; older payments follow
 * the payment date. Dates are in 2040-2042, except the live payment.
 */
class PaymentSessionAdmissionTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private MajorProgram $mp;

    private Program $program;

    private AcademicSession $running;   // 2040: the session the early payments' dates fall in

    private AcademicSession $admitted;  // 2041: the session they are admitted into

    private AcademicSession $later;     // 2042

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'pa'.substr(md5(uniqid('', true)), 0, 8);
        $this->mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->running = AcademicSession::query()->create(['name' => substr("R$u", 0, 20), 'start_date' => '2040-01-01', 'end_date' => '2040-12-31', 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $this->admitted = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => '2041-01-01', 'end_date' => '2041-12-31', 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $this->later = AcademicSession::query()->create(['name' => substr("L$u", 0, 20), 'start_date' => '2042-01-01', 'end_date' => '2042-12-31', 'is_active' => false, 'major_program_id' => $this->mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->mp->id, 'name' => "P $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
    }

    private function user(string $tag): User
    {
        return User::query()->create(['email' => "$tag{$this->u}@test.local", 'username' => "$tag{$this->u}", 'first_name' => 'X', 'last_name' => $tag, 'password_hash' => bcrypt('x')]);
    }

    private function pay(User $user, string $category, string $paidAt, ?int $studentId = null): Payment
    {
        $fee = FeeType::query()->create(['name' => "$category {$this->u}".random_int(1, 99999), 'category' => $category, 'amount' => 1000, 'is_active' => true, 'major_program_id' => $this->mp->id]);
        $invoice = Invoice::query()->create(['user_id' => $user->id, 'student_id' => $studentId, 'invoice_number' => 'I'.uniqid(), 'fee_type_id' => $fee->id,
            'amount' => 1000, 'amount_paid' => 0, 'due_date' => $paidAt, 'status' => 'PENDING', 'issued_by' => $user->id]);

        return Payment::query()->create(['invoice_id' => $invoice->id, 'amount' => 1000, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => 'PA-'.uniqid(), 'status' => 'COMPLETED', 'paid_at' => $paidAt, 'is_test_mode' => false]);
    }

    public function test_an_applicants_application_fee_belongs_to_the_session_they_apply_into(): void
    {
        $applicant = $this->user('ap');
        DB::table('admission_program_choices')->insert(['user_id' => $applicant->id, 'session_id' => $this->admitted->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'created_at' => now(), 'updated_at' => now()]);

        $p = $this->pay($applicant, 'APPLICATION', '2040-10-15 10:00:00'); // October, during the running session
        $this->assertSame($this->admitted->id, (int) $p->session_id);
        $this->assertSame('ADMISSION', $p->session_source);

        $this->assertSame($this->admitted->id, (int) $this->pay($applicant, 'ACCEPTANCE', '2040-11-20 10:00:00')->session_id);
    }

    public function test_tuition_follows_admission_only_while_they_are_an_applicant(): void
    {
        $user = $this->user('st');
        DB::table('admission_program_choices')->insert(['user_id' => $user->id, 'session_id' => $this->admitted->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'created_at' => now(), 'updated_at' => now()]);
        $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M{$this->u}", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2041-01-01', 'status' => 'ACTIVE']);
        DB::table('students')->where('id', $student->id)->update(['entry_session_id' => $this->admitted->id, 'created_at' => '2041-01-05 00:00:00']);

        // Paid before they had a student record: an applicant then.
        $early = $this->pay($user, 'TUITION', '2040-12-10 10:00:00');
        $this->assertSame($this->admitted->id, (int) $early->session_id);
        $this->assertSame('ADMISSION', $early->session_source);

        // Paid as a student: no longer the admission rule.
        $asStudent = $this->pay($user, 'TUITION', '2042-02-10 10:00:00', $student->id);
        $this->assertSame($this->later->id, (int) $asStudent->session_id);
        $this->assertSame('PAYMENT_DATE', $asStudent->session_source);
    }

    public function test_a_student_paying_now_pays_into_the_active_session(): void
    {
        $user = $this->user('nw');
        $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "N{$this->u}", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2041-01-01', 'status' => 'ACTIVE']);
        DB::table('students')->where('id', $student->id)->update(['entry_session_id' => $this->admitted->id, 'created_at' => now()->subYear()]);
        DB::table('academic_sessions')->where('id', $this->later->id)->update(['is_active' => true]);

        foreach (['TUITION', 'ACCEPTANCE', 'HOSTEL'] as $category) {
            $p = $this->pay($user, $category, now()->toDateTimeString(), $student->id);
            $this->assertSame($this->later->id, (int) $p->session_id, $category);
            $this->assertSame('ACTIVE', $p->session_source, $category);
        }
    }

    public function test_other_fees_follow_the_payment_date(): void
    {
        $applicant = $this->user('ot');
        DB::table('admission_program_choices')->insert(['user_id' => $applicant->id, 'session_id' => $this->admitted->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame($this->running->id, (int) $this->pay($applicant, 'HOSTEL', '2040-10-15 10:00:00')->session_id);
    }
}
