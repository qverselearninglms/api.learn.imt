<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Admission\AdmissionCycle;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Production 2026-11-19: submitting through the dynamic form (answers[...])
 * on a major program whose form got the copied Personal Information step
 * answered 500.
 */
class DynamicSubmitTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;
    private AcademicSession $session;
    private Program $program;

    /** @param bool $withDocumentsStep false = a major program form that never asks for documents */
    private function arrange(bool $withDocumentsStep = true): void
    {
        config(['filesystems.documents' => 'local']);
        $u = 'ds' . substr(md5(uniqid('', true)), 0, 8);
        $this->user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->user->id, 'role_id' => Role::query()->where('name', 'applicant')->value('id')]);

        $major = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $major->id]);
        AdmissionCycle::query()->create(['session_id' => $this->session->id, 'status' => 'OPEN', 'application_start_date' => now()->subDay(), 'application_end_date' => null]);
        $faculty = Faculty::query()->create(['name' => "Faculty $u", 'code' => substr("F$u", 0, 10)]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr("D$u", 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $major->id, 'name' => "Prog $u", 'code' => substr("P$u", 0, 20), 'degree_type' => 'ND', 'duration_years' => 2, 'min_credit_units' => 60]);

        // The major program's own form: a Documents step with the passport, then the copy migration adds Personal Information.
        $docs = DB::table('admission_step_definitions')->insertGetId(['group' => 'FORM', 'step_key' => 'DOCUMENTS', 'step_order' => 5, 'label' => 'Documents', 'is_required' => true, 'is_active' => true, 'major_program_id' => $major->id, 'created_at' => now(), 'updated_at' => now()]);
        $withDocumentsStep && DB::table('admission_form_fields')->insert(['admission_step_definition_id' => $docs, 'key' => 'passport', 'label' => 'Passport', 'type' => 'FILE', 'order' => 1, 'system_key' => 'passport', 'is_required' => true, 'is_active' => true, 'locked_required' => true, 'width' => 'FULL', 'repeatable' => false, 'created_at' => now(), 'updated_at' => now()]);
        (require database_path('migrations/2026_11_18_000004_copy_personal_info_step_to_major_program_forms.php'))->up();

        // Fees ahead of the form: paid (not what this test is about).
        $this->partialMock(\App\Modules\Admission\Services\AdmissionStageProgressService::class, fn ($m) => $m->shouldReceive('assertFeesPaidBefore')->andReturn(true));
        // Application fee paid.
        $feeTypeId = DB::table('fee_types')->where('name', 'Application Fee')->value('id')
            ?? DB::table('fee_types')->insertGetId(['name' => 'Application Fee', 'amount' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('invoices')->insert(['user_id' => $this->user->id, 'fee_type_id' => $feeTypeId, 'invoice_number' => "INV$u", 'amount' => 100, 'amount_paid' => 100, 'status' => 'PAID', 'due_date' => now(), 'issued_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);

    }

    private function submit(array $documentsAnswers, array $flat = [])
    {
        return $this->actingAs($this->user, 'api')->post('/api/v1/admissions/applications', $flat + [
            'entryMode' => 'UTME', 'sessionId' => $this->session->id, 'programId' => $this->program->id,
            'firstName' => 'Ada', 'lastName' => 'Okeke', 'email' => $this->user->email, 'phoneNumber' => '08030000000',
            'nationality' => 'Nigeria', 'startTerm' => $this->session->name, 'studyMode' => 'online', 'agreeToTerms' => '1',
            'answers' => array_filter([
                'PERSONAL_INFO' => [
                    'nationality' => 'Nigeria', 'state_of_origin' => 'Enugu', 'lga' => 'Nsukka', 'religion' => 'Christianity',
                    'dob' => '2000-01-01', 'gender' => 'FEMALE', 'hometown' => 'Nsukka', 'hometown_address' => '12 Long Street, Nsukka',
                    'contact_address' => '12 Long Street, Nsukka', 'has_disability' => '0',
                ],
                'DOCUMENTS' => $documentsAnswers,
            ]),
        ], ['Accept' => 'application/json']);
    }

    private function applicationIds()
    {
        return DB::table('admission_applications')->where('user_id', $this->user->id)->pluck('id');
    }

    public function test_an_applicant_submits_through_the_dynamic_form(): void
    {
        $this->arrange();
        $response = $this->submit(['passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)]);

        $this->assertSame(201, $response->status(), (string) $response->getContent());
        $this->assertSame(1, $this->applicationIds()->count());
        $this->assertSame(1, DB::table('application_documents')->whereIn('application_id', $this->applicationIds())->count());
        // The "application received" email goes out with no template configured.
        $this->assertSame('SENT', DB::table('notifications')->where('user_id', $this->user->id)->where('channel', 'EMAIL')->value('status'));
    }

    public function test_a_passport_sent_on_a_form_without_a_documents_step_is_kept(): void
    {
        $this->arrange(false);
        $response = $this->submit([], ['passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)]);

        $this->assertSame(201, $response->status(), (string) $response->getContent());
        $this->assertSame('passport', DB::table('application_documents')->whereIn('application_id', $this->applicationIds())->value('document_type'));
    }

    public function test_an_admin_emails_the_applicant_and_sees_it_in_the_history(): void
    {
        $this->arrange();
        $this->submit(['passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)])->assertCreated();
        $id = $this->applicationIds()->first();
        $admin = User::query()->create(['email' => "adm{$this->user->username}@test.local", 'username' => "adm{$this->user->username}", 'first_name' => 'Meka', 'last_name' => 'Ugo', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $this->actingAs($admin, 'api')->postJson("/api/v1/admissions/applications/$id/email", ['subject' => 'Missing O-Level result', 'message' => 'Please upload your O-Level result.'])
            ->assertOk()->assertJsonPath('data.sent', true);
        $this->actingAs($admin, 'api')->getJson("/api/v1/admissions/applications/$id/emails")
            ->assertOk()->assertJsonPath('data.0.subject', 'Missing O-Level result')->assertJsonPath('data.0.by', 'Meka Ugo');
        $this->actingAs($this->user, 'api')->postJson("/api/v1/admissions/applications/$id/email", ['subject' => 'x y z', 'message' => 'hello there'])->assertForbidden();
    }

    public function test_an_old_portal_passport_link_is_shown(): void
    {
        $this->arrange();
        $this->submit(['passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)])->assertCreated();
        $id = $this->applicationIds()->first();
        DB::table('application_documents')->where('application_id', $id)->delete();
        DB::table('admission_applications')->where('id', $id)->update(['custom_fields' => json_encode(['passport' => 'https://res.cloudinary.com/x/ada.jpg', 'otherDocuments' => '["https://res.cloudinary.com/x/waec.pdf"]'])]);

        $this->actingAs($this->user, 'api')->getJson("/api/v1/admissions/applications/$id")
            ->assertOk()
            ->assertJsonPath('data.personal_info.passport_url', 'https://res.cloudinary.com/x/ada.jpg')
            ->assertJsonCount(2, 'data.documents')
            // The whole stored record, grouped, for the reviewer.
            ->assertJsonPath('data.details.0.title', 'Application')
            ->assertJsonFragment(['label' => 'State of origin', 'value' => 'Enugu']);
    }

    public function test_a_denied_applicant_corrects_and_resubmits(): void
    {
        $this->arrange();
        $this->submit(['passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)])->assertCreated();
        $app = DB::table('admission_applications')->where('user_id', $this->user->id)->first();
        $admin = User::query()->create(['email' => "rv{$this->user->username}@test.local", 'username' => "rv{$this->user->username}", 'first_name' => 'Meka', 'last_name' => 'Ugo', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        $this->actingAs($admin, 'api')->patchJson("/api/v1/admissions/applications/{$app->id}/review", ['status' => 'denied', 'denial_reason' => 'O-Level result missing'])->assertOk();

        // The process page shows the reason and the way back to the form, not a dead end.
        $stages = $this->actingAs($this->user, 'api')->getJson('/api/v1/admission/me/stages')->assertOk()->json('data.stages');
        $form = collect($stages)->firstWhere('type', 'FORM');
        if ($form !== null) {
            $this->assertSame('APPLICATION_REJECTED', $form['blockedReason']);
            $this->assertSame('O-Level result missing', $form['state']['denialReason']);
            $this->assertTrue($form['state']['canResubmit']);
        }

        $r = $this->submit(['passport' => UploadedFile::fake()->image('passport2.jpg', 400, 400)]); $this->assertSame(201, $r->status(), (string) $r->getContent());

        $after = DB::table('admission_applications')->where('user_id', $this->user->id)->get();
        $this->assertCount(1, $after, 'the same application is reused');
        $this->assertSame($app->application_number, $after[0]->application_number);
        $this->assertSame('pending', $after[0]->status);
        $this->assertSame(1, (int) $after[0]->resubmission_count);
        $this->assertNull($after[0]->review_comments);
        $this->assertSame('O-Level result missing', json_decode($after[0]->previous_submissions, true)[0]['reason']);
        $this->assertSame(1, DB::table('application_documents')->where('application_id', $app->id)->count(), 'only the new documents are current');

        $this->actingAs($admin, 'api')->getJson("/api/v1/admissions/applications/{$app->id}")
            ->assertOk()->assertJsonPath('data.resubmission_count', 1)
            ->assertJsonPath('data.previous_submissions.0.denial_reason', 'O-Level result missing')
            ->assertJsonPath('data.previous_submissions.0.denied_by', 'Meka Ugo');

        // While it is being reviewed again, no further submission.
        $this->submit(['passport' => UploadedFile::fake()->image('passport3.jpg', 400, 400)])->assertStatus(409);
    }

    public function test_the_process_is_never_empty_even_with_no_default_steps(): void
    {
        $this->arrange();
        $this->submit(['passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)])->assertCreated();
        // The worst case: no institution default PROCESS steps at all, and none on the major program.
        DB::table('admission_step_definitions')->where('group', 'PROCESS')->update(['is_active' => false]);

        $stages = $this->actingAs($this->user, 'api')->getJson('/api/v1/admission/me/stages')->assertOk()->json('data.stages');
        $this->assertNotEmpty($stages);
        $this->assertContains('FORM', array_column($stages, 'type'));

        $this->artisan('admission:explain-stages', ['email' => $this->user->email])->assertSuccessful();
    }
}
