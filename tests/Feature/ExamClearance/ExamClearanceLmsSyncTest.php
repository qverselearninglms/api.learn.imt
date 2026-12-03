<?php

namespace Tests\Feature\ExamClearance;

use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncEnrollment;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\User\Student;
use App\Modules\ExamClearance\Models\ExamClearanceLmsGroup;
use App\Modules\ExamClearance\Services\ExamClearanceLmsSyncService;
use App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/** Moodle exam lock: the "Exam cleared" group per offering (README "Moodle exam lock"), with a faked MoodleApiClient. */
class ExamClearanceLmsSyncTest extends TestCase
{
    use BuildsExamClearanceWorld;
    use DatabaseTransactions;

    private int $moodleCourseId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->setPolicy(['exam_lms_lock_enabled' => true]);
        $this->moodleCourseId = random_int(500000, 900000);
        $syncCourse = MoodleSyncCourse::query()->create([
            'course_offering_id' => $this->offeringFirst->id, 'moodle_course_id' => $this->moodleCourseId,
            'moodle_short_name' => 'EC' . $this->moodleCourseId, 'moodle_full_name' => 'Exam clearance course', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH',
        ]);
        $this->syncCourseId = $syncCourse->id;
    }

    private int $syncCourseId;

    /** A student enrolled in the first-semester offering, mapped and enrolled on Moodle; returns [student, moodleUserId]. */
    private function moodleStudent(float $paid): array
    {
        $student = $this->makeStudent();
        $this->invoice($student, 100000, $paid);
        $moodleUserId = random_int(500000, 900000);
        $syncUser = MoodleSyncUser::query()->create(['user_id' => $student->user_id, 'moodle_user_id' => $moodleUserId, 'moodle_username' => 'u' . $moodleUserId, 'moodle_role' => 'student', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);
        $enrollment = StudentEnrollment::query()->where('student_id', $student->id)->where('offering_id', $this->offeringFirst->id)->firstOrFail();
        MoodleSyncEnrollment::query()->create(['enrollment_id' => $enrollment->id, 'moodle_sync_user_id' => $syncUser->id, 'moodle_sync_course_id' => $this->syncCourseId, 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH']);

        return [$student, $moodleUserId];
    }

    public function test_offering_sync_creates_the_group_adds_cleared_and_removes_locked_students(): void
    {
        [, $clearedUser] = $this->moodleStudent(60000);
        [, $lockedUser] = $this->moodleStudent(10000);
        $this->makeStudent(); // enrolled but no Moodle account: skipped

        $this->mock(MoodleApiClient::class, function ($m) use ($clearedUser, $lockedUser) {
            $m->shouldReceive('getCourseGroups')->once()->with($this->moodleCourseId)->andReturn([['id' => 3, 'courseid' => $this->moodleCourseId, 'name' => 'Tutorial A']]);
            $m->shouldReceive('createGroups')->once()->with(Mockery::on(fn ($g) => $g[0]['name'] === 'Exam cleared' && $g[0]['courseid'] === $this->moodleCourseId))->andReturn([['id' => 77]]);
            $m->shouldReceive('addGroupMembers')->once()->with([['groupid' => 77, 'userid' => $clearedUser]])->andReturn([]);
            $m->shouldReceive('deleteGroupMembers')->once()->with([['groupid' => 77, 'userid' => $lockedUser]])->andReturn([]);
        });

        $row = app(ExamClearanceLmsSyncService::class)->syncOffering($this->offeringFirst);

        self::assertSame('SYNCED', $row->status);
        self::assertSame(77, (int) $row->moodle_group_id);
        self::assertSame(1, $row->member_count);
        self::assertNull($row->error);
    }

    public function test_an_existing_group_is_reused(): void
    {
        [, $clearedUser] = $this->moodleStudent(100000);
        $this->mock(MoodleApiClient::class, function ($m) use ($clearedUser) {
            $m->shouldReceive('getCourseGroups')->andReturn([['id' => 41, 'courseid' => $this->moodleCourseId, 'name' => 'Exam cleared']]);
            $m->shouldNotReceive('createGroups');
            $m->shouldReceive('addGroupMembers')->once()->with([['groupid' => 41, 'userid' => $clearedUser]])->andReturn([]);
            $m->shouldNotReceive('deleteGroupMembers');
        });

        self::assertSame(41, (int) app(ExamClearanceLmsSyncService::class)->syncOffering($this->offeringFirst)->moodle_group_id);
    }

    public function test_a_web_service_error_is_recorded_as_failed_naming_the_function(): void
    {
        $this->moodleStudent(60000);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldReceive('getCourseGroups')->andThrow(new RuntimeException('Moodle API call [core_group_get_course_groups] returned an error: Access control exception'));
        });

        $row = app(ExamClearanceLmsSyncService::class)->syncOffering($this->offeringFirst);

        self::assertSame('FAILED', $row->status);
        self::assertStringContainsString('core_group_get_course_groups', $row->error);
        self::assertStringContainsString('enable the web-service function', $row->error);
        self::assertSame('FAILED', ExamClearanceLmsGroup::query()->where('course_offering_id', $this->offeringFirst->id)->value('status'));
    }

    public function test_an_offering_without_a_moodle_course_is_failed_with_a_message(): void
    {
        $this->mock(MoodleApiClient::class, fn ($m) => $m->shouldNotReceive('getCourseGroups'));

        $row = app(ExamClearanceLmsSyncService::class)->syncOffering($this->offeringSecond);

        self::assertSame('FAILED', $row->status);
        self::assertStringContainsString('no Moodle course', $row->error);
    }

    public function test_one_student_sync_after_payment_adds_them(): void
    {
        [$student, $moodleUserId] = $this->moodleStudent(60000);
        $this->mock(MoodleApiClient::class, function ($m) use ($moodleUserId) {
            $m->shouldReceive('getCourseGroups')->andReturn([['id' => 41, 'name' => 'Exam cleared']]);
            $m->shouldReceive('addGroupMembers')->once()->with([['groupid' => 41, 'userid' => $moodleUserId]])->andReturn([]);
            $m->shouldNotReceive('deleteGroupMembers');
        });

        app(ExamClearanceLmsSyncService::class)->syncStudent($student->id);

        self::assertSame('SYNCED', ExamClearanceLmsGroup::query()->where('course_offering_id', $this->offeringFirst->id)->value('status'));
    }

    public function test_the_dispatcher_is_a_no_op_when_the_lock_is_off_and_never_throws(): void
    {
        [$student] = $this->moodleStudent(60000);
        $this->setPolicy(['exam_lms_lock_enabled' => false]);
        $this->mock(MoodleApiClient::class, function ($m) {
            $m->shouldNotReceive('getCourseGroups');
            $m->shouldNotReceive('addGroupMembers');
        });

        $dispatcher = app(ExamClearanceSyncDispatcher::class);
        $dispatcher->afterPayment($student->id);
        $dispatcher->afterEnrollment($student->id, $this->offeringFirst->id);
        $dispatcher->afterOverrideChanged($student->id, $this->first->id);
        $dispatcher->afterSemesterActivated($this->first->id, $this->mp->id);
        $dispatcher->afterSessionActivated($this->session->id, $this->mp->id);
        $dispatcher->afterPayment(999999999); // unknown student: still no exception
        $this->app->terminate();

        self::assertNull(ExamClearanceLmsGroup::query()->where('course_offering_id', $this->offeringFirst->id)->first());
    }

    public function test_the_dispatcher_runs_the_sync_after_the_response_when_the_lock_is_on(): void
    {
        [$student, $moodleUserId] = $this->moodleStudent(60000);
        $this->mock(MoodleApiClient::class, function ($m) use ($moodleUserId) {
            $m->shouldReceive('getCourseGroups')->andReturn([['id' => 41, 'name' => 'Exam cleared']]);
            $m->shouldReceive('addGroupMembers')->once()->with([['groupid' => 41, 'userid' => $moodleUserId]])->andReturn([]);
        });

        app(ExamClearanceSyncDispatcher::class)->afterPayment($student->id);
        self::assertNull(ExamClearanceLmsGroup::query()->where('course_offering_id', $this->offeringFirst->id)->first(), 'deferred until after the response');

        $this->app->terminate();
        self::assertSame('SYNCED', ExamClearanceLmsGroup::query()->where('course_offering_id', $this->offeringFirst->id)->value('status'));
    }
}
