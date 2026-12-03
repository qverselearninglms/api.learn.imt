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
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 2026-12-01: an old-portal invoice for several prepaid sessions is corrected to the fee; the rest is credit. */
class PrepaidLegacyInvoiceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_prepaid_legacy_invoice_is_corrected_to_the_fee(): void
    {
        $u = 'pp'.substr(md5(uniqid('', true)), 0, 6);
        $l = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $y = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => now()->subMonths(6), 'end_date' => now()->addMonths(5), 'is_active' => false, 'major_program_id' => $mp->id]);
        $f = Faculty::query()->create(['name' => "F $u", 'code' => substr($u, 0, 10)]);
        $d = Department::query()->create(['faculty_id' => $f->id, 'name' => "D $u", 'code' => substr($u, 0, 10)]);
        $p = Program::query()->create(['department_id' => $d->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $admin = User::query()->create(['email' => "{$u}a@test.local", 'username' => "{$u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);
        $user = User::query()->create(['email' => "{$u}s@test.local", 'username' => "{$u}s", 'first_name' => 'S', 'last_name' => 'S', 'password_hash' => bcrypt('x')]);
        $s = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $p->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME',
            'admission_date' => now(), 'status' => 'ACTIVE', 'current_level_id' => $l->id, 'entry_session_id' => $y->id]);
        $fee = FeeType::query()->create(['name' => "T $u", 'category' => 'TUITION', 'amount' => 195000, 'is_active' => true, 'student_type' => 'ALL', 'session_id' => $y->id]);
        $inv = DB::table('invoices')->insertGetId(['user_id' => $user->id, 'student_id' => $s->id, 'invoice_number' => "LEG-$u", 'fee_type_id' => $fee->id, 'session_id' => $y->id,
            'amount' => 585000, 'amount_paid' => 487500, 'due_date' => now(), 'status' => 'PARTIALLY_PAID', 'issued_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);

        $row = collect($this->actingAs($admin, 'api')->getJson("/api/v1/users/students/records-check?upToSessionId={$y->id}&majorProgramId={$mp->id}")->assertOk()->json('data.students'))->firstWhere('studentId', $s->id);
        $this->assertContains('INVOICE_ABOVE_PRICE', array_column($row['flags'], 'code'));

        $this->actingAs($admin, 'api')->postJson('/api/v1/users/students/records-check/fix', ['action' => 'correct_invoices', 'studentIds' => [$s->id], 'upToSessionId' => $y->id])->assertOk();
        $this->assertEquals(195000, (float) DB::table('invoices')->where('id', $inv)->value('amount'));
        $this->assertSame('PAID', DB::table('invoices')->where('id', $inv)->value('status'));

        // The rest (292,500 credit) goes to the next session's unpaid tuition.
        $y2 = AcademicSession::query()->create(['name' => substr("B$u", 0, 20), 'start_date' => now()->addMonths(6), 'end_date' => now()->addMonths(17), 'is_active' => false, 'major_program_id' => $mp->id]);
        DB::table('payments')->insert(['invoice_id' => $inv, 'amount' => 487500, 'method' => 'BANK_TRANSFER', 'gateway' => 'LEGACY', 'reference_number' => "LEGACY-ADJ-$u", 'status' => 'COMPLETED', 'paid_at' => now()]);
        $next = DB::table('invoices')->insertGetId(['user_id' => $user->id, 'student_id' => $s->id, 'invoice_number' => "N-$u", 'fee_type_id' => $fee->id, 'session_id' => $y2->id,
            'amount' => 195000, 'amount_paid' => 0, 'due_date' => now(), 'status' => 'PENDING', 'issued_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin, 'api')->postJson('/api/v1/users/students/records-check/fix', ['action' => 'carry_credit', 'studentIds' => [$s->id], 'upToSessionId' => $y->id])->assertOk();
        $this->assertEquals(195000, (float) DB::table('invoices')->where('id', $next)->value('amount_paid'));
        $this->assertEquals(292500, (float) DB::table('invoices')->where('id', $inv)->value('amount_paid'));
    }
}
