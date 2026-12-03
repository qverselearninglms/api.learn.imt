<?php

namespace Tests\Feature\LegacyMigration;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Level;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-12-02: old application forms with no application here. The owner is
 * the old row that existed when the form was filled; the newest form wins;
 * a student gets an approved application and the admission link.
 */
class ApplicationFormBackfillTest extends TestCase
{
    use DatabaseTransactions;

    public function test_missing_student_application_is_made_from_the_old_form(): void
    {
        $u = 'af'.substr(md5(uniqid('', true)), 0, 6);
        $l100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $mp = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $y = AcademicSession::query()->create(['name' => substr("A$u", 0, 20), 'start_date' => now()->subYear(), 'end_date' => now()->addMonth(), 'is_active' => false, 'major_program_id' => $mp->id]);
        $fa = Faculty::query()->create(['name' => "F $u", 'code' => substr($u, 0, 10)]);
        $de = Department::query()->create(['faculty_id' => $fa->id, 'name' => "D $u", 'code' => substr($u, 0, 10)]);
        $p = Program::query()->create(['department_id' => $de->id, 'major_program_id' => $mp->id, 'name' => "P $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $admin = User::query()->create(['email' => "{$u}a@test.local", 'username' => "{$u}a", 'first_name' => 'A', 'last_name' => 'A', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'super_admin')->value('id')]);
        $user = User::query()->create(['email' => "{$u}s@test.local", 'username' => "{$u}s", 'first_name' => 'Ada', 'last_name' => 'Obi', 'password_hash' => bcrypt('x')]);
        $s = Student::query()->create(['user_id' => $user->id, 'matric_number' => "M$u", 'program_id' => $p->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME',
            'admission_date' => now(), 'status' => 'ACTIVE', 'current_level_id' => $l100->id, 'entry_session_id' => $y->id]);

        $oldId = (string) random_int(70_000_000, 79_999_999);
        $orphanId = (string) random_int(80_000_000, 89_999_999);
        $arch = fn (string $t, string $id, array $d) => DB::table('legacy_archive_rows')->insert(['legacy_table' => $t, 'legacy_id' => $id, 'row_hash' => str_repeat('e', 64), 'data' => json_encode($d)]);
        $arch('users', $oldId, ['id' => (int) $oldId, 'first_name' => 'Ada', 'last_name' => 'Obi', 'email' => "{$u}s@test.local", 'phone_number' => '08030000000', 'created_at' => '2024-11-01 00:00:00', 'reg_number' => "M$u"]);
        DB::table('legacy_id_map')->insert(['legacy_table' => 'users', 'legacy_id' => $oldId, 'entity' => 'user', 'new_table' => 'users', 'new_id' => $user->id]);
        $form = fn (int $fid, string $owner, string $date, string $lga) => $arch('application_forms', (string) $fid, ['id' => $fid, 'user_id' => (int) $owner, 'gender' => 'female', 'lga' => $lga,
            'hometown' => 'Nkanu', 'hometown_address' => 'A', 'contact_address' => 'B', 'religion' => 'Christianity', 'disability' => 'None', 'dob' => '1995-01-01', 'passport' => 'p.jpg',
            'created_at' => $date, 'updated_at' => $date, 'deleted_at' => null]);
        $old = random_int(90_000_000, 94_999_999);
        $form($old, $oldId, '2024-11-20 10:00:00', 'Old LGA');
        $form($old + 1, $oldId, '2024-12-01 10:00:00', 'Newest LGA');
        $form($old + 2, $orphanId, '2024-12-01 10:00:00', 'Orphan');   // owner not in the archive

        $admin2 = $this->actingAs($admin, 'api');
        $preview = $admin2->getJson('/api/v1/system/legacy-migration/application-forms')->assertOk()->json('data');
        $mine = collect($preview['rows'])->whereIn('formId', [$old, $old + 1, $old + 2])->keyBy('formId');
        $this->assertSame('CREATED', $mine[$old + 1]['status']);
        $this->assertSame('SUPERSEDED', $mine[$old]['status']);
        $this->assertSame('NO_OWNER', $mine[$old + 2]['status']);
        $this->assertFalse(DB::table('admission_applications')->where('user_id', $user->id)->exists(), 'preview: rolled back');

        $admin2->postJson('/api/v1/system/legacy-migration/application-forms')->assertOk();
        $app = DB::table('admission_applications')->where('user_id', $user->id)->first();
        $this->assertSame('approved', $app->status);
        $this->assertSame('Newest LGA', $app->lga_of_origin);
        $this->assertSame($app->id, (int) DB::table('admissions')->where('id', $s->fresh()->admission_id)->value('application_id'));

        $again = collect($admin2->getJson('/api/v1/system/legacy-migration/application-forms')->json('data.rows'))->firstWhere('formId', $old + 1);
        $this->assertSame('EXISTS', $again['status']);
    }
}
