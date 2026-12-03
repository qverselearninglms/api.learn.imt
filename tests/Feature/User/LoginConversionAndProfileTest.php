<?php

namespace Tests\Feature\User;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\MoodleSync\Services\MoodleSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-26: an applicant who has paid acceptance and tuition becomes a
 * student when they log in; a student missing required details sees only
 * "Complete your profile" until they (or an admin) fill them in.
 */
class LoginConversionAndProfileTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private Program $program;

    private AcademicSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $u = $this->u = 'lp'.substr(md5(uniqid('', true)), 0, 8);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->session = AcademicSession::query()->create(['name' => '2061/2062', 'start_date' => '2061-10-01', 'end_date' => '2062-09-30', 'is_active' => false, 'major_program_id' => $mp->id]);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr('L'.$u, 0, 8), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $this->mock(MoodleSyncService::class, fn ($m) => $m->shouldReceive('pushUser')->andReturnNull());
    }

    private function user(string $name, string $role): User
    {
        $user = User::query()->create(['email' => "$name@test.local", 'username' => $name, 'first_name' => 'T', 'last_name' => $name, 'password_hash' => bcrypt('secret-123'), 'is_active' => true]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id')]);

        return $user;
    }

    private function pay(User $user, string $category, float $amount, float $invoiceAmount): void
    {
        $fee = FeeType::query()->create(['name' => "$category {$this->u}".random_int(1, 99999), 'category' => $category, 'amount' => $invoiceAmount, 'is_active' => true]);
        $inv = Invoice::query()->create(['user_id' => $user->id, 'invoice_number' => 'LP-'.uniqid(), 'fee_type_id' => $fee->id, 'amount' => $invoiceAmount,
            'amount_paid' => 0, 'due_date' => now(), 'status' => 'PENDING', 'issued_by' => $user->id]);
        Payment::query()->create(['invoice_id' => $inv->id, 'amount' => $amount, 'method' => 'GATEWAY', 'gateway' => 'credo', 'reference_number' => 'LP-'.uniqid(),
            'status' => 'COMPLETED', 'paid_at' => now(), 'is_test_mode' => false]);
    }

    private function applicant(string $tag): User
    {
        $a = $this->user($tag.$this->u, 'applicant');
        DB::table('admission_program_choices')->insert(['user_id' => $a->id, 'session_id' => $this->session->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'created_at' => now(), 'updated_at' => now()]);

        return $a;
    }

    public function test_a_paid_applicant_logs_in_as_a_student(): void
    {
        $paid = $this->applicant('pd');
        $this->pay($paid, 'ACCEPTANCE', 30000, 30000);
        $this->pay($paid, 'TUITION', 97500, 195000);

        $roles = $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $paid->email, 'password' => 'secret-123'])->assertOk()->json('user.roles');
        $this->assertContains('student', $roles);
        $this->assertNotContains('applicant', $roles);
        $student = Student::query()->where('user_id', $paid->id)->first();
        $this->assertNotNull($student);
        $this->assertSame($this->session->id, (int) $student->entry_session_id);

        // Not enough tuition: stays an applicant.
        $short = $this->applicant('sh');
        $this->pay($short, 'ACCEPTANCE', 30000, 30000);
        $this->pay($short, 'TUITION', 50000, 195000);
        $roles = $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $short->email, 'password' => 'secret-123'])->assertOk()->json('user.roles');
        $this->assertContains('applicant', $roles);
        $this->assertFalse(Student::query()->where('user_id', $short->id)->exists());
    }

    public function test_old_portal_paid_invoices_without_payment_rows_count(): void
    {
        // The migration records "marked paid, no Credo receipt" as a PAID invoice with no payment row.
        $legacy = $this->applicant('lg');
        foreach (['ACCEPTANCE' => 30000, 'TUITION' => 195000] as $category => $amount) {
            $fee = FeeType::query()->create(['name' => "$category {$this->u}L", 'category' => $category, 'amount' => $amount, 'is_active' => true]);
            Invoice::query()->create(['user_id' => $legacy->id, 'invoice_number' => 'LG-'.uniqid(), 'fee_type_id' => $fee->id, 'amount' => $category === 'ACCEPTANCE' ? 0 : $amount,
                'amount_paid' => $category === 'ACCEPTANCE' ? 0 : $amount, 'due_date' => now(), 'status' => 'PAID', 'issued_by' => $legacy->id]);
        }

        $roles = $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $legacy->email, 'password' => 'secret-123'])->assertOk()->json('user.roles');
        $this->assertContains('student', $roles);
        $this->assertTrue(Student::query()->where('user_id', $legacy->id)->exists());
    }

    public function test_a_student_record_with_only_the_applicant_role_gets_the_student_role(): void
    {
        $stuck = $this->user('sk'.$this->u, 'applicant');
        Student::query()->create(['user_id' => $stuck->id, 'matric_number' => 'SK/'.$this->u, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => now(), 'status' => 'ACTIVE']);

        $roles = $this->postJson('/api/v1/auth/login', ['emailOrUsername' => $stuck->email, 'password' => 'secret-123'])->assertOk()->json('user.roles');
        $this->assertContains('student', $roles);
        $this->assertNotContains('applicant', $roles);
    }

    public function test_a_student_completes_their_profile(): void
    {
        $user = $this->user('st'.$this->u, 'student');
        $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => "MP{$this->u}", 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'DISTANCE',
            'admission_date' => now(), 'status' => 'ACTIVE']);

        $check = $this->actingAs($user, 'api')->getJson('/api/v1/users/students/me/profile-check')->assertOk()->json('data');
        $this->assertFalse($check['complete']);
        $this->assertContains('dateOfBirth', array_column($check['missing'], 'field'));

        $this->actingAs($user, 'api')->putJson('/api/v1/users/students/me/profile', [
            'dateOfBirth' => '1995-04-02', 'gender' => 'female', 'stateOfOrigin' => 'Enugu', 'phoneNumber' => '08030000000', 'guardianName' => 'Ada Obi', 'guardianPhone' => '08031111111',
        ])->assertOk();
        DB::table('students')->where('id', $student->id)->update(['passport_photo' => 'https://example.test/p.jpg']);
        $this->assertTrue($this->actingAs($user, 'api')->getJson('/api/v1/users/students/me/profile-check')->json('data.complete'));

        // Once set, the student cannot change their date of birth; an admin can.
        $this->actingAs($user, 'api')->putJson('/api/v1/users/students/me/profile', ['dateOfBirth' => '1990-01-01'])->assertStatus(422);
        $admin = $this->user('ad'.$this->u, 'super_admin');
        $this->actingAs($admin, 'api')->putJson("/api/v1/users/students/{$student->id}/profile", ['dateOfBirth' => '1990-01-01'])->assertOk()
            ->assertJsonPath('data.values.dateOfBirth', '1990-01-01');
    }
}
