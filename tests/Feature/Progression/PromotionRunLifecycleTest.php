<?php

namespace Tests\Feature\Progression;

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
use App\Models\Progression\PromotionPolicy;
use App\Models\Progression\PromotionRun;
use App\Models\Progression\StudentSessionStanding;
use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\GradeScale;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultSheet;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Progression\Jobs\CommitPromotionRunJob;
use App\Modules\Progression\Jobs\PreviewPromotionRunJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Session promotion (A47) §6 — the full preview → override → commit → reverse round trip against real data. */
class PromotionRunLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private MajorProgram $mp;
    private AcademicSession $source;
    private AcademicSession $target;
    private Semester $sourceSem1;
    private Semester $sourceSem2;
    private Semester $targetSem1;
    private Program $program;
    private Level $level100;
    private Level $level200;
    private Student $student;
    private int $seq = 0;
    private Course $course100;
    private CourseOffering $targetOffering100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function uniq(): string
    {
        return 'PR' . substr(md5(uniqid('', true)), 0, 8) . (++$this->seq);
    }

    private function buildWorld(): void
    {
        $u = $this->uniq();
        $this->mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);

        $this->level100 = Level::query()->firstOrCreate(['numeric_value' => 100], ['name' => '100 Level']);
        $this->level200 = Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);

        $this->source = AcademicSession::query()->create(['major_program_id' => $this->mp->id, 'name' => "S1-$u", 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'is_active' => true]);
        $this->sourceSem1 = Semester::query()->create(['academic_session_id' => $this->source->id, 'name' => 'First', 'start_date' => '2025-09-01', 'end_date' => '2026-01-31']);
        $this->sourceSem2 = Semester::query()->create(['academic_session_id' => $this->source->id, 'name' => 'Second', 'start_date' => '2026-02-01', 'end_date' => '2026-07-31']);

        $this->target = AcademicSession::query()->create(['major_program_id' => $this->mp->id, 'name' => "S2-$u", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
        $this->targetSem1 = Semester::query()->create(['academic_session_id' => $this->target->id, 'name' => 'First', 'start_date' => '2026-09-01', 'end_date' => '2027-01-31']);
        Semester::query()->create(['academic_session_id' => $this->target->id, 'name' => 'Second', 'start_date' => '2027-02-01', 'end_date' => '2027-07-31']);

        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10), 'major_program_id' => $this->mp->id]);
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $dept->id, 'major_program_id' => $this->mp->id, 'name' => "Prog $u", 'code' => substr($u, 0, 10), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);

        $course = Course::query()->create(['code' => "C$u", 'title' => "Course $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level100->id, 'owning_department_id' => $dept->id]);
        \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course->id, 'is_required' => true]);
        $sourceOffering = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->source->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'OPEN']);
        $this->course100 = $course;
        $this->targetOffering100 = CourseOffering::query()->create(['course_id' => $course->id, 'academic_session_id' => $this->target->id, 'semester_id' => $this->targetSem1->id, 'status' => 'OPEN']);

        FeeType::query()->create(['name' => "Tuition $u", 'category' => 'TUITION', 'amount' => 50000, 'is_active' => true]);

        $userAccount = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Stu', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $userAccount->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);
        $this->student = Student::query()->create([
            'user_id' => $userAccount->id, 'matric_number' => "M$u", 'program_id' => $this->program->id, 'current_level_id' => $this->level100->id,
            'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2025-09-01', 'status' => 'ACTIVE',
        ]);

        $standing = StudentSessionStanding::query()->create([
            'student_id' => $this->student->id, 'academic_session_id' => $this->source->id, 'program_id' => $this->program->id,
            'level_id' => $this->level100->id, 'registration_status' => 'REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN',
        ]);

        StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $sourceOffering->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'ENROLLED']);

        $scheme = GradingScheme::query()->create(['name' => "Scheme $u", 'scheme_type' => 'SIMPLE_AVERAGE', 'pass_mark' => 40, 'ca_weight_percent' => 30, 'exam_weight_percent' => 70, 'is_active' => true]);
        GradeScale::query()->create(['grading_scheme_id' => $scheme->id, 'grade' => 'A', 'min_score' => 70, 'max_score' => 100, 'grade_point' => 5]);
        Grade::query()->create([
            'student_id' => $this->student->id, 'course_id' => $course->id, 'semester_id' => $this->sourceSem1->id,
            'total_score' => 80, 'grade_point' => 5.0, 'status' => 'PUBLISHED',
        ]);
        ResultSheet::query()->create(['course_offering_id' => $sourceOffering->id, 'status' => 'PUBLISHED']);
        CgpaHistory::query()->create(['student_id' => $this->student->id, 'semester_id' => $this->sourceSem1->id, 'gpa' => 5.0, 'cgpa' => 5.0, 'total_credit_units' => 3]);
        CgpaHistory::query()->create(['student_id' => $this->student->id, 'semester_id' => $this->sourceSem2->id, 'gpa' => 5.0, 'cgpa' => 5.0, 'total_credit_units' => 3]);

        unset($standing);
    }

    private function admin(): User
    {
        $u = $this->uniq();
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Admin', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'admin')->value('id')]);

        return $user->fresh();
    }

    /**
     * Two-phase progression phase 1 through the service, not HTTP: POST /activate defers fee
     * generation and the exam-clearance dispatch ->afterResponse(), which in tests only fire on the
     * NEXT request (see the round-trip test's notes), so later HTTP calls could race them.
     */
    private function openTarget(User $admin): \App\Models\Progression\SessionTransition
    {
        return app(\App\Modules\Progression\Services\SessionTransitionService::class)
            ->open($this->target->fresh(), $this->source->fresh(), $this->targetSem1, $admin)['transition'];
    }

    private function previewAndCommit(User $admin, ?string $overrideTo = null): PromotionRun
    {
        $runService = app(\App\Modules\Progression\Services\PromotionRunService::class);
        $run = $runService->create($this->mp->id, $this->source->id, $this->target->id, $admin);
        (new PreviewPromotionRunJob($run->id))->handle(
            app(\App\Modules\Progression\Services\PromotionDataGatherer::class),
            app(\App\Modules\Progression\Services\PromotionEngine::class),
        );
        $run = PromotionRun::query()->findOrFail($run->id);
        self::assertSame('PREVIEW_READY', $run->status, (string) $run->error);
        if ($overrideTo !== null) {
            $runService->overrideOne($run, $run->items()->firstOrFail()->id, $overrideTo, 'Board decision', $admin);
        }
        $runService->commit($run, $this->target->name, $admin);
        (new CommitPromotionRunJob($run->id, $admin->id))->handle();

        $run = PromotionRun::query()->findOrFail($run->id);
        self::assertSame('COMMITTED', $run->status, (string) $run->error);

        return $run;
    }

    private function feeType(string $name, ?Level $level, int $amount = 20000): FeeType
    {
        return FeeType::query()->create(['name' => $name . ' ' . $this->uniq(), 'category' => 'OTHER', 'amount' => $amount, 'is_active' => true, 'level_id' => $level?->id, 'major_program_id' => $this->mp->id]);
    }

    private function targetStanding(): StudentSessionStanding
    {
        return StudentSessionStanding::query()->where('student_id', $this->student->id)->where('academic_session_id', $this->target->id)->firstOrFail();
    }

    public function test_close_readiness_is_ready_once_everything_is_in_place(): void
    {
        $admin = $this->admin();
        $this->openTarget($admin);
        $resp = $this->actingAs($admin, 'api')->getJson("/api/v1/academic-sessions/{$this->source->id}/close-readiness?target_session_id={$this->target->id}")->assertOk();
        $resp->assertJsonPath('data.ready', true);
    }

    public function test_full_round_trip_preview_override_commit_reverse(): void
    {
        $admin = $this->admin();
        $this->openTarget($admin);

        // Create + commit go through PromotionRunService directly, not HTTP — both dispatch a job via
        // ->afterResponse(), whose terminating callback only fires on the framework's NEXT
        // request/terminate cycle in tests (not immediately), so a second HTTP call in the same test can
        // race it. Same reason ResultTestCase::pull() bypasses HTTP/async for the pull job.
        $run = app(\App\Modules\Progression\Services\PromotionRunService::class)->create($this->mp->id, $this->source->id, $this->target->id, $admin);
        $runId = $run->id;

        (new PreviewPromotionRunJob($runId))->handle(
            app(\App\Modules\Progression\Services\PromotionDataGatherer::class),
            app(\App\Modules\Progression\Services\PromotionEngine::class),
        );

        $run = PromotionRun::query()->findOrFail($runId);
        self::assertSame('PREVIEW_READY', $run->status);
        self::assertSame(1, $run->total);

        $item = $run->items()->firstOrFail();
        self::assertSame('PROMOTED', $item->system_outcome);
        self::assertSame($this->level200->id, $item->final_next_level_id);

        // Override to REPEAT_LEVEL with a reason — service call, not HTTP: any HTTP call in this test
        // flushes the still-pending create() dispatch's terminating callback (Laravel only fires
        // ->afterResponse() callbacks on the *next* request/terminate in tests, not immediately), which
        // would re-run the preview job and, since it defaults to keepOverrides=false, stomp the override.
        $runService = app(\App\Modules\Progression\Services\PromotionRunService::class);
        $item = $runService->overrideOne($run, $item->id, 'REPEAT_LEVEL', 'Academic misconduct investigation pending', $admin);
        self::assertSame('REPEAT_LEVEL', $item->final_outcome);

        // Commit — service call, not HTTP, same reason.
        $runService->commit($run, $this->target->name, $admin);
        (new CommitPromotionRunJob($runId, $admin->id))->handle();

        $run->refresh();
        self::assertSame('COMMITTED', $run->status);

        $sourceStanding = StudentSessionStanding::query()->where('student_id', $this->student->id)->where('academic_session_id', $this->source->id)->firstOrFail();
        self::assertSame('FINALIZED', $sourceStanding->state);
        self::assertSame('REPEAT_LEVEL', $sourceStanding->outcome);

        $targetStanding = StudentSessionStanding::query()->where('student_id', $this->student->id)->where('academic_session_id', $this->target->id)->firstOrFail();
        self::assertSame('OPEN', $targetStanding->state);
        self::assertSame($this->level100->id, $targetStanding->level_id); // REPEAT_LEVEL keeps the level.

        $this->student->refresh();
        self::assertSame($this->level100->id, $this->student->current_level_id);

        // Reverse — service call, not HTTP, same reason.
        $runService->reverse($run, 'Investigation concluded, redo the run', $admin);

        $run->refresh();
        self::assertSame('REVERSED', $run->status);

        $sourceStanding->refresh();
        self::assertSame('OPEN', $sourceStanding->state);
        self::assertSame('PENDING', $sourceStanding->outcome);

        // Two-phase progression (2026-11-24) — changed expectation: the target standing is no longer
        // voided; it goes back to the provisional standing phase 1 created (200 Level).
        $targetStanding->refresh();
        self::assertSame('OPEN', $targetStanding->state);
        self::assertTrue($targetStanding->is_provisional);
        self::assertSame($this->level200->id, $targetStanding->level_id);
        self::assertSame($this->level200->id, $this->student->fresh()->current_level_id);
    }

    public function test_discard_before_commit(): void
    {
        $admin = $this->admin();
        $this->openTarget($admin);
        $runService = app(\App\Modules\Progression\Services\PromotionRunService::class);
        $run = $runService->create($this->mp->id, $this->source->id, $this->target->id, $admin);

        $runService->discard($run, $admin);
        self::assertSame('DISCARDED', PromotionRun::query()->findOrFail($run->id)->status);
    }

    public function test_debt_gate_blocks_registration_and_a_debt_override_lifts_it(): void
    {
        $admin = $this->admin();
        PromotionPolicy::forMajorProgram($this->mp->id)->update(['block_registration_on_prior_debt' => true]);

        \App\Models\Payment\Invoice::query()->create([
            'user_id' => $this->student->user_id, 'student_id' => $this->student->id, 'session_id' => $this->source->id,
            'invoice_number' => 'INV-' . $this->uniq(), 'fee_type_id' => FeeType::query()->first()->id,
            'amount' => 50000, 'amount_paid' => 0, 'due_date' => now(), 'status' => 'PENDING', 'issued_by' => $admin->id,
        ]);

        // Target standing must exist for the gate to have something to evaluate.
        $targetStanding = StudentSessionStanding::query()->create([
            'student_id' => $this->student->id, 'academic_session_id' => $this->target->id, 'program_id' => $this->program->id,
            'level_id' => $this->level100->id, 'registration_status' => 'NOT_REGISTERED', 'outcome' => 'PENDING', 'state' => 'OPEN',
        ]);

        $resp = $this->actingAs($this->student->user, 'api')->getJson("/api/v1/me/registration-context?semester_id={$this->targetSem1->id}")->assertOk();
        // The full standing (2026-12-03), the shape the registration page checks.
        foreach (['student_id', 'academic_session', 'program', 'next_level', 'system_outcome', 'is_overridden', 'gpa', 'financial_status', 'debt_override'] as $key) {
            self::assertArrayHasKey($key, $resp->json('data.standing'), "standing.$key");
        }
        self::assertSame($this->target->id, $resp->json('data.standing.academic_session.id'));
        self::assertFalse($resp->json('data.gate.can_register'));
        self::assertSame('OUTSTANDING_DEBT', $resp->json('data.gate.blockers.0.code'));

        $this->actingAs($admin, 'api')->postJson("/api/v1/session-standings/{$targetStanding->id}/debt-override", ['reason' => 'Payment plan agreed'])->assertOk();

        $resp = $this->actingAs($this->student->user, 'api')->getJson("/api/v1/me/registration-context?semester_id={$this->targetSem1->id}")->assertOk();
        self::assertTrue($resp->json('data.gate.can_register'));
    }

    /**
     * B19.5/B21 — a real live bug: a required course at the student's OWN CURRENT level, never
     * yet graded (because the semester it's offered in hasn't happened/been graded yet), was
     * being flagged as a NOT_TAKEN carryover "from an earlier level" — it isn't one, it's simply
     * this semester's own coursework. A carryover must come from a strictly lower level.
     */
    public function test_a_required_current_level_course_with_no_grade_yet_is_not_a_carryover(): void
    {
        $u = $this->uniq();
        $currentLevelCourse = \App\Models\Course\Course::query()->create([
            'code' => "CUR{$u}", 'title' => "Current Level Course {$u}", 'credit_units' => 3,
            'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level100->id,
        ]);
        \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $currentLevelCourse->id, 'is_required' => true]);

        $policy = PromotionPolicy::forMajorProgram($this->mp->id);
        $outstanding = app(\App\Modules\Progression\Services\CarryoverService::class)->outstandingCourses($this->student->fresh()->load('currentLevel'), $policy);

        self::assertFalse(
            $outstanding->contains(fn (array $row) => $row['course']->id === $currentLevelCourse->id),
            'A required course at the student\'s own current level with no grade yet must not appear as a carryover.'
        );
    }

    /**
     * 2026-12-03: a lower-level course the student registered for and whose
     * result isn't published yet is awaiting a result, not a NOT_TAKEN
     * carryover; one never registered still is.
     */
    public function test_a_registered_lower_level_course_awaiting_its_result_is_not_a_carryover(): void
    {
        $u = $this->uniq();
        $mk = function (string $code) {
            $c = Course::query()->create(['code' => $code, 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level100->id]);
            \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $c->id, 'is_required' => true]);

            return $c;
        };
        $taken = $mk("TK$u");
        $never = $mk("NV$u");
        $o = CourseOffering::query()->create(['course_id' => $taken->id, 'academic_session_id' => $this->source->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'CLOSED']);
        StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $o->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'ENROLLED']);
        $level200 = \App\Models\Academic\Level::query()->firstOrCreate(['numeric_value' => 200], ['name' => '200 Level']);
        $this->student->update(['current_level_id' => $level200->id]);

        $policy = PromotionPolicy::forMajorProgram($this->mp->id);
        $ids = app(\App\Modules\Progression\Services\CarryoverService::class)
            ->outstandingCourses($this->student->fresh()->load('currentLevel'), $policy, $this->targetSem1)->map(fn ($r) => $r['course']->id)->all();

        self::assertNotContains($taken->id, $ids, 'registered, result pending: not a carryover');
        self::assertContains($never->id, $ids, 'never registered: NOT_TAKEN');
    }

    /**
     * Two-phase progression (2026-11-24) — replaces the B26 missing-grades-carryover test: the
     * option is gone. GRADES_MISSING always refuses the run, and sending missing_grades is a 422.
     */
    public function test_missing_grades_always_block_and_the_carryover_option_is_refused(): void
    {
        $admin = $this->admin();
        $this->openTarget($admin);

        $ungraded = Course::query()->create(['code' => 'UG' . $this->uniq(), 'title' => 'Ungraded course', 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level100->id]);
        \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $ungraded->id, 'is_required' => true]);
        $ungradedOffering = CourseOffering::query()->create(['course_id' => $ungraded->id, 'academic_session_id' => $this->source->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'OPEN']);
        StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $ungradedOffering->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'ENROLLED']);

        try {
            app(\App\Modules\Progression\Services\PromotionRunService::class)->create($this->mp->id, $this->source->id, $this->target->id, $admin);
            self::fail('Expected READINESS_FAILED.');
        } catch (\App\Modules\Progression\Exceptions\ProgressionException $e) {
            self::assertSame('READINESS_FAILED', $e->errorCode);
            $blocker = collect($e->context['readiness']['blockers'])->firstWhere('code', 'GRADES_MISSING');
            self::assertNotNull($blocker);
            self::assertContains($this->student->id, $blocker['context']['studentIds']);
        }

        $this->actingAs($admin, 'api')->postJson('/api/v1/promotion-runs', [
            'major_program_id' => $this->mp->id, 'source_session_id' => $this->source->id, 'target_session_id' => $this->target->id, 'missing_grades' => 'CARRYOVER',
        ])->assertStatus(422)->assertJsonPath('code', 'MISSING_GRADES_NOT_ALLOWED');
    }

    public function test_phase_one_creates_provisional_standings_moves_the_level_does_not_lock_and_is_idempotent(): void
    {
        $admin = $this->admin();

        $readiness = $this->actingAs($admin, 'api')->getJson("/api/v1/academic-sessions/{$this->target->id}/open-readiness?source_session_id={$this->source->id}")->assertOk();
        $readiness->assertJsonPath('data.ready', true)->assertJsonPath('data.students_to_move', 1)->assertJsonPath('data.transition', null);

        $resp = $this->actingAs($admin, 'api')->postJson("/api/v1/academic-sessions/{$this->target->id}/activate", ['source_session_id' => $this->source->id])->assertOk();
        $resp->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.active_semester_id', $this->targetSem1->id)
            ->assertJsonPath('data.transition.provisional_count', 1)
            ->assertJsonPath('data.transition.source_session_id', $this->source->id);

        $standing = $this->targetStanding();
        self::assertTrue($standing->is_provisional);
        self::assertSame('OPEN', $standing->state);
        self::assertSame($this->level200->id, $standing->level_id);
        self::assertSame($this->level200->id, $this->student->fresh()->current_level_id);

        // Nothing frozen: source switched off but not locked, its semesters not locked, source standing still OPEN.
        $source = $this->source->fresh();
        self::assertFalse((bool) $source->is_active);
        self::assertNull($source->locked_at);
        self::assertNull($this->sourceSem1->fresh()->locked_at);
        self::assertNull($this->sourceSem2->fresh()->locked_at);
        self::assertSame('OPEN', StudentSessionStanding::query()->where('student_id', $this->student->id)->where('academic_session_id', $this->source->id)->value('state'));

        // Idempotent: a second run never duplicates or overwrites.
        $transition = $this->openTarget($admin);
        self::assertSame(1, $transition->provisional_count);
        self::assertSame(1, StudentSessionStanding::query()->where('student_id', $this->student->id)->where('academic_session_id', $this->target->id)->count());
        self::assertSame(1, \App\Models\Progression\SessionTransition::query()->where('source_session_id', $this->source->id)->where('target_session_id', $this->target->id)->count());

        $this->actingAs($this->student->user, 'api')->getJson('/api/v1/me/session-standings')->assertOk()->assertJsonPath('data.0.is_provisional', true);
        $this->actingAs($admin, 'api')->getJson("/api/v1/session-transitions?major_program_id={$this->mp->id}")->assertOk()->assertJsonPath('data.0.provisional_count', 1);
    }

    public function test_lock_semester_refuses_until_its_results_are_published(): void
    {
        $admin = $this->admin();

        $draftCourse = Course::query()->create(['code' => 'DR' . $this->uniq(), 'title' => 'Still grading', 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level100->id]);
        \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $draftCourse->id, 'is_required' => false]);
        $draftOffering = CourseOffering::query()->create(['course_id' => $draftCourse->id, 'academic_session_id' => $this->source->id, 'semester_id' => $this->sourceSem1->id, 'status' => 'OPEN']);
        $sheet = ResultSheet::query()->create(['course_offering_id' => $draftOffering->id, 'status' => 'APPROVED']);
        // The deprecated flag must not soften this any more.
        PromotionPolicy::forMajorProgram($this->mp->id)->update(['require_published_results_before_next_semester' => false]);

        $resp = $this->actingAs($admin, 'api')->postJson("/api/v1/semesters/{$this->sourceSem1->id}/lock")->assertStatus(422);
        $resp->assertJsonPath('code', 'READINESS_FAILED');
        self::assertContains('RESULT_SHEETS_NOT_APPROVED', collect($resp->json('readiness.blockers'))->pluck('code')->all());
        self::assertNull($this->sourceSem1->fresh()->locked_at);

        $sheet->update(['status' => 'PUBLISHED']);
        $this->sourceSem1->update(['is_active' => true]);
        $check = $this->actingAs($admin, 'api')->getJson("/api/v1/semesters/{$this->sourceSem1->id}/rollover-readiness")->assertOk();
        self::assertTrue($check->json('data.ready'));
        self::assertContains('SEMESTER_STILL_ACTIVE', collect($check->json('data.warnings'))->pluck('code')->all());

        $this->actingAs($admin, 'api')->postJson("/api/v1/semesters/{$this->sourceSem1->id}/lock")->assertOk();
        self::assertNotNull($this->sourceSem1->fresh()->locked_at);
    }

    public function test_session_close_readiness_new_rules(): void
    {
        $admin = $this->admin();

        // Target not opened yet; source semesters NOT locked — that is no longer a blocker.
        $codes = fn () => collect(app(\App\Modules\Progression\Services\ReadinessService::class)->sessionClose($this->source->fresh(), $this->target->fresh())['blockers'])->pluck('code')->all();
        self::assertContains('NEXT_SESSION_NOT_OPEN', $codes());
        self::assertNotContains('SESSION_NOT_LOCKED', $codes());

        $this->openTarget($admin);
        self::assertSame([], $codes());

        // An APPROVED-but-unpublished sheet now blocks.
        $sheet = ResultSheet::query()->where('course_offering_id', CourseOffering::query()->where('course_id', $this->course100->id)->where('semester_id', $this->sourceSem1->id)->value('id'))->firstOrFail();
        $sheet->update(['status' => 'APPROVED']);
        self::assertContains('RESULT_SHEETS_NOT_APPROVED', $codes());
    }

    public function test_commit_with_a_repeat_level_student_drops_wrong_level_enrollments_and_fixes_invoices_and_reverse_restores_it(): void
    {
        $admin = $this->admin();
        $fee200 = $this->feeType('200L dues', $this->level200);
        $fee100 = $this->feeType('100L dues', $this->level100);

        $this->openTarget($admin);
        app(\App\Modules\Progression\Services\SessionFeeGenerationService::class)->generateForActivatedSession($this->target->fresh(), $admin);
        $invoice200 = \App\Models\Payment\Invoice::query()->where('student_id', $this->student->id)->where('fee_type_id', $fee200->id)->firstOrFail();
        self::assertFalse(\App\Models\Payment\Invoice::query()->where('student_id', $this->student->id)->where('fee_type_id', $fee100->id)->exists());

        // Registered during phase 1 at the provisional level: one 200L course, plus the 100L one.
        $course200 = Course::query()->create(['code' => 'L2' . $this->uniq(), 'title' => '200L course', 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level200->id]);
        \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $course200->id, 'is_required' => true]);
        $offering200 = CourseOffering::query()->create(['course_id' => $course200->id, 'academic_session_id' => $this->target->id, 'semester_id' => $this->targetSem1->id, 'status' => 'OPEN']);
        $wrong = StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $offering200->id, 'semester_id' => $this->targetSem1->id, 'status' => 'ENROLLED', 'created_at' => now()->subMinute()]);
        $right = StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $this->targetOffering100->id, 'semester_id' => $this->targetSem1->id, 'status' => 'ENROLLED', 'created_at' => now()->subMinute()]);

        $run = $this->previewAndCommit($admin, 'REPEAT_LEVEL');

        $item = $run->items()->firstOrFail();
        self::assertTrue($item->level_adjusted);
        self::assertSame($this->level200->id, $item->provisional_level_id);
        self::assertSame([$wrong->id], $item->dropped_enrollment_ids);
        self::assertSame([$invoice200->id], $item->cancelled_invoice_ids);
        self::assertCount(1, $item->created_invoice_ids);
        self::assertSame(1, $run->level_adjusted_count);

        self::assertSame('DROPPED', $wrong->fresh()->status);
        self::assertSame('ENROLLED', $right->fresh()->status);
        self::assertSame('CANCELLED', $invoice200->fresh()->status);
        $invoice100 = \App\Models\Payment\Invoice::query()->findOrFail($item->created_invoice_ids[0]);
        self::assertSame($fee100->id, $invoice100->fee_type_id);
        self::assertSame('PENDING', $invoice100->status);

        $target = $this->targetStanding();
        self::assertFalse($target->is_provisional);
        self::assertSame($this->level100->id, $target->level_id);
        self::assertSame($run->id, $target->promotion_run_id);
        self::assertSame($this->level100->id, $this->student->fresh()->current_level_id);

        // The commit froze the source session itself.
        self::assertTrue($run->locked_session);
        self::assertEqualsCanonicalizing([$this->sourceSem1->id, $this->sourceSem2->id], $run->locked_semester_ids);
        self::assertNotNull($this->source->fresh()->locked_at);
        self::assertNotNull($this->sourceSem2->fresh()->locked_at);

        $items = $this->actingAs($admin, 'api')->getJson("/api/v1/promotion-runs/{$run->id}/items?level_adjusted=1")->assertOk();
        $items->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.level_adjusted', true)
            ->assertJsonPath('data.0.provisional_level.id', $this->level200->id)
            ->assertJsonPath('data.0.dropped_enrollment_count', 1)
            ->assertJsonPath('data.0.cancelled_invoice_count', 1)
            ->assertJsonPath('data.0.created_invoice_count', 1)
            ->assertJsonPath('data.0.fee_adjustment_needed', false);
        $this->actingAs($admin, 'api')->getJson("/api/v1/promotion-runs/{$run->id}")->assertOk()
            ->assertJsonPath('data.locked_session', true)->assertJsonPath('data.level_adjusted_count', 1)->assertJsonPath('data.is_reversible', true);

        // Reverse: back to the provisional state phase 1 left.
        app(\App\Modules\Progression\Services\PromotionRunService::class)->reverse($run->fresh(), 'Board reconsidered', $admin);

        $target->refresh();
        self::assertTrue($target->is_provisional);
        self::assertSame('OPEN', $target->state);
        self::assertSame($this->level200->id, $target->level_id);
        self::assertNull($target->promotion_run_id);
        self::assertSame($this->level200->id, $this->student->fresh()->current_level_id);
        self::assertSame('ENROLLED', $wrong->fresh()->status);
        self::assertSame('PENDING', $invoice200->fresh()->status);
        self::assertSame('CANCELLED', $invoice100->fresh()->status);
        self::assertNull($this->source->fresh()->locked_at);
        self::assertNull($this->sourceSem1->fresh()->locked_at);
        self::assertSame('OPEN', StudentSessionStanding::query()->where('student_id', $this->student->id)->where('academic_session_id', $this->source->id)->value('state'));
    }

    public function test_graduating_student_provisional_standing_is_voided(): void
    {
        $admin = $this->admin();
        $fee200 = $this->feeType('200L dues', $this->level200);
        $this->openTarget($admin);
        app(\App\Modules\Progression\Services\SessionFeeGenerationService::class)->generateForActivatedSession($this->target->fresh(), $admin);
        $enrollment = StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $this->targetOffering100->id, 'semester_id' => $this->targetSem1->id, 'status' => 'ENROLLED', 'created_at' => now()->subMinute()]);

        $run = $this->previewAndCommit($admin, 'GRADUATING');

        $target = $this->targetStanding();
        self::assertSame('VOIDED', $target->state);
        self::assertSame('DROPPED', $enrollment->fresh()->status);
        self::assertSame('CANCELLED', \App\Models\Payment\Invoice::query()->where('student_id', $this->student->id)->where('fee_type_id', $fee200->id)->value('status'));
        self::assertSame($this->level100->id, $this->student->fresh()->current_level_id);
        self::assertSame([$enrollment->id], $run->items()->firstOrFail()->dropped_enrollment_ids);

        app(\App\Modules\Progression\Services\PromotionRunService::class)->reverse($run->fresh(), 'Not graduating yet', $admin);
        $target->refresh();
        self::assertSame('OPEN', $target->state);
        self::assertTrue($target->is_provisional);
        self::assertSame('ENROLLED', $enrollment->fresh()->status);
    }

    public function test_a_registration_made_after_the_commit_blocks_reverse(): void
    {
        $admin = $this->admin();
        $this->openTarget($admin);
        $run = $this->previewAndCommit($admin);
        $run->update(['committed_at' => now()->subMinutes(5)]);

        self::assertTrue($run->fresh()->isReversible());
        StudentEnrollment::query()->create(['student_id' => $this->student->id, 'offering_id' => $this->targetOffering100->id, 'semester_id' => $this->targetSem1->id, 'status' => 'ENROLLED']);
        self::assertFalse($run->fresh()->isReversible());
    }

    public function test_policy_defaults_and_exam_clearance_fields(): void
    {
        $admin = $this->admin();
        $u = $this->uniq();
        $mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);

        $this->actingAs($admin, 'api')->getJson("/api/v1/promotion-policies/{$mp->id}")->assertOk()
            ->assertJsonPath('data.block_registration_on_prior_debt', false)
            ->assertJsonPath('data.exam_clearance_enabled', true)
            ->assertJsonPath('data.exam_min_tuition_percent', 50)
            ->assertJsonPath('data.exam_lms_lock_enabled', false);

        $this->actingAs($admin, 'api')->putJson("/api/v1/promotion-policies/{$mp->id}", ['exam_min_tuition_percent' => 0])->assertStatus(422);
        $this->actingAs($admin, 'api')->putJson("/api/v1/promotion-policies/{$mp->id}", ['exam_min_tuition_percent' => 70, 'exam_lms_lock_enabled' => true])->assertOk()
            ->assertJsonPath('data.exam_min_tuition_percent', 70)->assertJsonPath('data.exam_lms_lock_enabled', true);
    }

    /**
     * 2026-12-03: a carryover whose course runs in the other semester waits
     * for that semester; one of this semester with no offering is still flagged.
     */
    public function test_a_carryover_of_the_other_semester_waits_for_it(): void
    {
        $u = $this->uniq();
        $mk = function (string $code, int $term) {
            $c = Course::query()->create(['code' => $code, 'title' => $code, 'credit_units' => 2, 'course_type' => 'DEPARTMENTAL', 'level_id' => $this->level100->id, 'curriculum_semester' => $term]);
            \App\Models\Course\ProgramCourse::query()->create(['program_id' => $this->program->id, 'course_id' => $c->id, 'is_required' => true]);

            return $c;
        };
        $second = $mk("S2$u", 2);
        $first = $mk("S1$u", 1);
        $this->student->update(['current_level_id' => $this->level200->id]);

        $rows = app(\App\Modules\Progression\Services\CarryoverService::class)
            ->outstandingCourses($this->student->fresh()->load('currentLevel'), PromotionPolicy::forMajorProgram($this->mp->id), $this->targetSem1)
            ->keyBy(fn ($r) => $r['course']->id);

        self::assertFalse($rows->has($second->id), 'second-semester course: a carryover in the second semester');
        self::assertTrue($rows->has($first->id));
        self::assertTrue($rows[$first->id]['offeringMissing'], 'first-semester course with no offering is still flagged');
    }
}
