<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Admission\AdmissionCycle;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use App\Models\User\Student;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 2026-12-05 (Digital Orientation): a programme whose admission process has
 * no decision step admits the applicant when the form is submitted, into
 * the cohort they picked on it (the `cohortId` system field).
 */
class AutoAdmissionTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    private User $user;

    private AcademicSession $session;

    private Program $program;

    private int $nd;

    private int $hnd;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        config(['filesystems.documents' => 'local']);
        $this->u = $u = 'aa'.substr(md5(uniqid('', true)), 0, 8);

        $this->user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Ada', 'last_name' => 'Okeke', 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $this->user->id, 'role_id' => Role::query()->where('name', 'applicant')->value('id')]);

        $major = MajorProgram::query()->create(['code' => "M$u", 'name' => "Major $u"]);
        $this->session = AcademicSession::query()->create(['name' => substr("S$u", 0, 20), 'start_date' => now()->subDay(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $major->id]);
        AdmissionCycle::query()->create(['session_id' => $this->session->id, 'status' => 'OPEN', 'application_start_date' => now()->subDay(), 'application_end_date' => null]);
        $this->program = Program::query()->create(['department_id' => null, 'major_program_id' => $major->id, 'program_category' => 'CERTIFICATE', 'name' => "Orientation $u", 'code' => substr("O$u", 0, 20), 'degree_type' => 'Cert', 'duration_years' => 1, 'min_credit_units' => 0]);
        $this->nd = $this->cohort('ND', $this->program->id);
        $this->hnd = $this->cohort('HND', $this->program->id);

        // The programme's own process and form, over the institution default
        // (every default step switched off for this programme): choose the
        // programme, fill the form, done.
        foreach (DB::table('admission_step_definitions')->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id')->get() as $default) {
            $this->step($default->group, $default->step_key, $default->stage_type, (int) $default->step_order, false);
        }
        $this->step('PROCESS', "CHOICE$u", 'PROGRAM_CHOICE', 1);
        $this->step('PROCESS', "FORM$u", 'FORM', 2);
        $this->step('PROCESS', "DONE$u", 'COMPLETE', 3);
        $form = $this->step('FORM', 'ORIENTATION', null, 1);
        $this->field($form, 'cohort', 'SELECT', 1, 'cohortId', [['value' => "ND$u", 'label' => 'ND'], ['value' => "HND$u", 'label' => 'HND']]);
        $this->field($form, 'passport', 'FILE', 2, 'passport');
        $this->field($form, 'department', 'TEXT', 3);

        DB::table('admission_program_choices')->insert(['user_id' => $this->user->id, 'session_id' => $this->session->id, 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'study_mode' => 'online', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function cohort(string $code, int $programId): int
    {
        return (int) DB::table('cohorts')->insertGetId(['program_id' => $programId, 'code' => $code.$this->u, 'name' => "$code 2026-2027", 'start_date' => now()->toDateString(), 'end_date' => now()->addYear()->toDateString()]);
    }

    private function step(string $group, string $key, ?string $type, int $order, bool $active = true): int
    {
        return (int) DB::table('admission_step_definitions')->insertGetId(['group' => $group, 'step_key' => $key, 'stage_type' => $type, 'step_order' => $order, 'label' => $key, 'is_required' => true, 'is_active' => $active, 'program_id' => $this->program->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function field(int $stepId, string $key, string $type, int $order, ?string $systemKey = null, ?array $options = null): void
    {
        DB::table('admission_form_fields')->insert(['admission_step_definition_id' => $stepId, 'key' => $key, 'label' => ucfirst($key), 'type' => $type, 'order' => $order, 'system_key' => $systemKey, 'options' => $options !== null ? json_encode($options) : null, 'is_required' => true, 'is_active' => true, 'locked_required' => false, 'width' => 'FULL', 'repeatable' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function submit(string $cohort)
    {
        return $this->actingAs($this->user, 'api')->post('/api/v1/admissions/applications', [
            'entryMode' => 'UTME', 'sessionId' => $this->session->id, 'programId' => $this->program->id,
            'firstName' => 'Ada', 'lastName' => 'Okeke', 'email' => $this->user->email, 'phoneNumber' => '08030000000',
            'nationality' => 'Nigeria', 'startTerm' => $this->session->name, 'studyMode' => 'online', 'agreeToTerms' => '1',
            'answers' => ['ORIENTATION' => ['cohort' => $cohort, 'department' => 'Computer Science', 'passport' => UploadedFile::fake()->image('passport.jpg', 400, 400)]],
        ], ['Accept' => 'application/json']);
    }

    public function test_submitting_the_form_admits_the_applicant_into_the_chosen_cohort(): void
    {
        $response = $this->submit("HND{$this->u}");

        $this->assertSame(201, $response->status(), (string) $response->getContent());
        $student = Student::query()->where('user_id', $this->user->id)->first();
        $this->assertNotNull($student, 'the applicant became a student');
        $this->assertSame($this->program->id, (int) $student->program_id);
        $this->assertSame($this->hnd, (int) $student->current_cohort_id);
        $this->assertNotNull($student->passport_photo, 'the passport photo from the form');
        $this->assertTrue($this->user->fresh()->roles->pluck('name')->contains('student'));
        $application = DB::table('admission_applications')->where('user_id', $this->user->id)->first();
        $this->assertSame('approved', $application->status);
        $this->assertSame($this->hnd, (int) $application->cohort_id);
    }

    public function test_a_cohort_of_another_programme_is_refused(): void
    {
        $other = Program::query()->create(['department_id' => null, 'major_program_id' => $this->program->major_program_id, 'program_category' => 'CERTIFICATE', 'name' => "Other {$this->u}", 'code' => substr("X{$this->u}", 0, 20), 'degree_type' => 'Cert', 'duration_years' => 1, 'min_credit_units' => 0]);
        $foreign = $this->cohort('FX', $other->id);
        // The form offers it (a mistake in the options): still refused.
        DB::table('admission_form_fields')->where('key', 'cohort')->whereIn('admission_step_definition_id', DB::table('admission_step_definitions')->where('program_id', $this->program->id)->pluck('id'))
            ->update(['options' => json_encode([['value' => (string) $foreign, 'label' => 'Foreign']])]);

        $this->submit((string) $foreign)->assertStatus(422);

        $this->assertFalse(DB::table('admission_applications')->where('user_id', $this->user->id)->exists());
        $this->assertFalse(Student::query()->where('user_id', $this->user->id)->exists());
    }

    public function test_a_process_with_a_decision_step_still_waits_for_the_admin(): void
    {
        $this->step('PROCESS', "DECIDE{$this->u}", 'DECISION', 3);
        DB::table('admission_step_definitions')->where('program_id', $this->program->id)->where('step_key', "DONE{$this->u}")->update(['step_order' => 4]);

        $this->assertSame(201, $this->submit("ND{$this->u}")->status());

        $this->assertFalse(Student::query()->where('user_id', $this->user->id)->exists());
        $this->assertSame('pending', DB::table('admission_applications')->where('user_id', $this->user->id)->value('status'));
    }
}
