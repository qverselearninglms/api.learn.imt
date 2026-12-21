<?php

namespace Tests\Feature\ExamClearance;

use App\Models\Audit\AuditLog;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Modules\ExamClearance\Models\ExamClearanceLmsGroup;
use App\Modules\MoodleSync\Services\MoodleApiClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;

/** docs/two-phase-progression/API_CONTRACTS.md §7 — LMS exam activities, with a faked MoodleApiClient. */
class ExamClearanceLmsActivitiesTest extends TestCase
{
    use BuildsExamClearanceWorld;
    use DatabaseTransactions;

    private const GROUP = 12;

    private int $moodleCourseId;

    private FakeExamLockMoodle $moodle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        $this->setPolicy(['exam_lms_lock_enabled' => true]);
        config(['moodle.base_url' => 'https://lms.example']);

        $this->moodleCourseId = random_int(500000, 900000);
        MoodleSyncCourse::query()->create([
            'course_offering_id' => $this->offeringFirst->id, 'moodle_course_id' => $this->moodleCourseId,
            'moodle_short_name' => 'EA' . $this->moodleCourseId, 'moodle_full_name' => 'Exam activities course', 'sync_status' => 'SYNCED', 'sync_direction' => 'PUSH',
        ]);
        $this->makeStudent(); // the offering needs an ENROLLED student of the major program to be in scope

        $this->moodle = new FakeExamLockMoodle();
        $this->moodle->contents[$this->moodleCourseId] = [
            ['id' => 1, 'name' => 'Week 12', 'modules' => [
                self::mod(301, 'quiz', 'First semester exam', ['op' => '&', 'c' => [['type' => 'group', 'id' => self::GROUP]], 'showc' => [true]]),
                self::mod(302, 'quiz', 'Quiz on another group', ['op' => '&', 'c' => [['type' => 'group', 'id' => 99]], 'showc' => [true]]),
                self::mod(303, 'quiz', 'Negated', ['op' => '!&', 'c' => [['type' => 'group', 'id' => self::GROUP]], 'showc' => [true]]),
                self::mod(304, 'assign', 'Final exam script', ['op' => '&', 'c' => [['op' => '|', 'c' => [['type' => 'group', 'id' => self::GROUP]]]], 'showc' => [true]]),
                self::mod(305, 'quiz', 'Open quiz', null),
                self::mod(306, 'assign', 'Assignment 1', null),
                ['id' => 307, 'modname' => 'forum', 'name' => 'Announcements', 'visible' => 1, 'availability' => null],
            ]],
        ];
        $this->app->instance(MoodleApiClient::class, $this->moodle);
    }

    private static function mod(int $cmid, string $modname, string $name, ?array $availability): array
    {
        return ['id' => $cmid, 'modname' => $modname, 'name' => $name, 'visible' => 1, 'availability' => $availability !== null ? json_encode($availability) : null];
    }

    private function group(string $status = 'SYNCED', ?int $groupId = self::GROUP): ExamClearanceLmsGroup
    {
        return ExamClearanceLmsGroup::query()->create(['course_offering_id' => $this->offeringFirst->id, 'moodle_course_id' => $this->moodleCourseId,
            'moodle_group_id' => $groupId, 'status' => $status, 'member_count' => 0, 'last_synced_at' => now()]);
    }

    private function list(?string $query = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->staff('admin'), 'api')->getJson("/api/v1/exam-clearance/lms-activities?semester_id={$this->first->id}" . ($query ? "&$query" : ''));
    }

    /** @return array<int, array<string, mixed>> keyed by cmid */
    private static function byCmid(array $activities): array
    {
        return collect($activities)->keyBy('cmid')->all();
    }

    public function test_checklist_detects_each_restriction_state(): void
    {
        $this->group();

        $res = $this->list()->assertOk()
            ->assertJsonPath('data.lock_enabled', true)
            ->assertJsonPath('data.plugin_available', false)
            ->assertJsonPath('data.contents_available', true)
            ->assertJsonPath('data.moodle_base_url', 'https://lms.example')
            ->assertJsonPath('data.summary', ['courses' => 1, 'activities' => 6, 'restricted' => 1, 'not_restricted' => 5, 'no_group_yet' => 0, 'unknown' => 0]);

        $offering = collect($res->json('data.offerings'))->firstWhere('offering_id', $this->offeringFirst->id);
        self::assertSame(self::GROUP, $offering['moodle_group_id']);
        self::assertSame('SYNCED', $offering['group_status']);
        self::assertNull($offering['error']);
        $a = self::byCmid($offering['activities']);
        self::assertArrayNotHasKey(307, $a, 'forums are not listed');
        self::assertSame('RESTRICTED', $a[301]['restriction_state']);
        self::assertSame('NOT_RESTRICTED', $a[302]['restriction_state'], 'another group');
        self::assertSame('NOT_RESTRICTED', $a[303]['restriction_state'], 'negated root');
        self::assertSame('NOT_RESTRICTED', $a[304]['restriction_state'], 'nested only');
        self::assertSame('NOT_RESTRICTED', $a[305]['restriction_state'], 'empty');
        self::assertTrue($a[304]['suggested_exam']);
        self::assertFalse($a[306]['suggested_exam']);
        self::assertSame('Week 12', $a[301]['section_name']);
        self::assertSame('https://lms.example/course/modedit.php?update=301#id_availabilityconditionsheader', $a[301]['edit_url']);
        self::assertSame(1, $this->moodle->contentsCalls[$this->moodleCourseId]);

    }

    public function test_missing_availability_is_unknown_and_flags_contents_unavailable(): void
    {
        $this->group();
        $this->moodle->contents[$this->moodleCourseId][0]['modules'][] = ['id' => 308, 'modname' => 'quiz', 'name' => 'Hidden exam', 'visible' => 0];

        $res = $this->list()->assertOk()->assertJsonPath('data.contents_available', false)->assertJsonPath('data.summary.unknown', 1);
        $offering = $res->json('data.offerings.0');
        self::assertSame('UNKNOWN', self::byCmid($offering['activities'])[308]['restriction_state']);
        self::assertStringContainsString('moodle/course:manageactivities', $offering['error']);
    }

    public function test_no_group_yet(): void
    {
        $res = $this->list()->assertOk()->assertJsonPath('data.summary.no_group_yet', 6);
        self::assertSame('PENDING', $res->json('data.offerings.0.group_status'));
        self::assertSame('NO_GROUP_YET', $res->json('data.offerings.0.activities.0.restriction_state'));
    }

    public function test_contents_function_not_enabled_is_reported_not_500(): void
    {
        $this->group();
        $this->moodle->functions = ['core_group_get_course_groups'];

        $res = $this->list()->assertOk()->assertJsonPath('data.contents_available', false);
        self::assertStringContainsString('core_course_get_contents', $res->json('data.offerings.0.error'));
        self::assertSame([], $res->json('data.offerings.0.activities'));
        self::assertSame([], $this->moodle->contentsCalls);
    }

    public function test_a_moodle_error_on_contents_lands_on_the_offering(): void
    {
        $this->moodle->contentsError = 'Moodle API call [core_course_get_contents] failed with HTTP 500.';
        $this->list()->assertOk()->assertJsonPath('data.contents_available', false)
            ->assertJsonPath('data.offerings.0.error', 'Moodle API call [core_course_get_contents] failed with HTTP 500.');
    }

    public function test_restrict_needs_the_plugin(): void
    {
        $this->group();
        $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [302], 'restrict' => true])
            ->assertStatus(409)->assertJsonPath('code', 'PLUGIN_NOT_INSTALLED');
        self::assertSame([], $this->moodle->restrictCalls);
    }

    public function test_restrict_is_refused_when_the_lock_is_off(): void
    {
        $this->setPolicy(['exam_lms_lock_enabled' => false]);
        $this->moodle->pluginInstalled = true;
        $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [302], 'restrict' => true])
            ->assertStatus(422)->assertJsonPath('code', 'LMS_LOCK_DISABLED');
    }

    public function test_restrict_rejects_an_activity_from_another_course(): void
    {
        $this->group();
        $this->moodle->pluginInstalled = true;
        $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [302, 9999], 'restrict' => true])
            ->assertStatus(422)->assertJsonPath('code', 'ACTIVITY_NOT_IN_COURSE')->assertJsonPath('cmids', [9999]);
        self::assertSame([], $this->moodle->restrictCalls);
    }

    public function test_restrict_applies_per_activity_and_keeps_going_after_a_failure(): void
    {
        $this->group();
        $this->moodle->pluginInstalled = true;
        $this->moodle->failCmids = [303];
        $admin = $this->staff('admin');

        $res = $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [302, 303], 'restrict' => true])
            ->assertOk();

        $results = self::byCmid($res->json('data.results'));
        self::assertTrue($results[302]['ok']);
        self::assertSame('RESTRICTED', $results[302]['restriction_state']);
        self::assertNull($results[302]['error']);
        self::assertFalse($results[303]['ok']);
        self::assertStringContainsString('nopermissions', $results[303]['error']);
        self::assertSame([[302, self::GROUP, true], [303, self::GROUP, true]], $this->moodle->restrictCalls);
        self::assertSame(1, $this->moodle->contentsCalls[$this->moodleCourseId]);
        self::assertTrue(AuditLog::query()->where('user_id', $admin->id)->where('entity_type', 'ExamClearanceLmsActivity')->where('entity_id', $this->offeringFirst->id)->exists());

        // Removing it.
        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [301], 'restrict' => false])
            ->assertOk()->assertJsonPath('data.results.0.restriction_state', 'NOT_RESTRICTED')->assertJsonPath('data.results.0.ok', true);
    }

    public function test_restrict_creates_and_syncs_the_group_first_when_there_is_none(): void
    {
        $this->moodle->pluginInstalled = true;

        $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [305], 'restrict' => true])
            ->assertOk()->assertJsonPath('data.results.0.ok', true);

        self::assertSame([[305, 55, true]], $this->moodle->restrictCalls, 'uses the group the sync just created');
        self::assertSame('SYNCED', ExamClearanceLmsGroup::query()->where('course_offering_id', $this->offeringFirst->id)->value('status'));
    }

    public function test_restrict_all_only_touches_not_restricted_suggested_activities(): void
    {
        $this->group();
        $this->moodle->pluginInstalled = true;

        $res = $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict-all', ['semester_id' => $this->first->id, 'only_suggested' => true])
            ->assertOk()->assertJsonPath('data.total', 4);

        // 301 already restricted, 306 "Assignment 1" not suggested.
        self::assertSame([302, 303, 304, 305], array_map(fn ($c) => $c[0], $this->moodle->restrictCalls));
        self::assertSame($this->offeringFirst->id, $res->json('data.offerings.0.offering_id'));
        self::assertCount(4, $res->json('data.offerings.0.results'));

        // Without only_suggested, 306 is included too.
        $this->moodle->restrictCalls = [];
        $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict-all', ['semester_id' => $this->first->id, 'only_suggested' => false])
            ->assertOk()->assertJsonPath('data.total', 5);
    }

    public function test_restrict_all_is_capped(): void
    {
        $this->group();
        $this->moodle->pluginInstalled = true;
        $modules = [];
        for ($i = 1; $i <= 501; $i++) {
            $modules[] = self::mod(10000 + $i, 'quiz', "Quiz $i", null);
        }
        $this->moodle->contents[$this->moodleCourseId] = [['id' => 1, 'name' => 'Exams', 'modules' => $modules]];

        $this->actingAs($this->staff('admin'), 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict-all', ['semester_id' => $this->first->id])
            ->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_ACTIVITIES')->assertJsonPath('count', 501);
        self::assertSame([], $this->moodle->restrictCalls);
    }

    public function test_permissions_and_validation(): void
    {
        $this->group();
        $this->moodle->pluginInstalled = true;
        $bursary = $this->staff('bursary');
        $body = ['offering_id' => $this->offeringFirst->id, 'cmids' => [302], 'restrict' => true];

        $this->actingAs($this->staff('hod'), 'api')->getJson("/api/v1/exam-clearance/lms-activities?semester_id={$this->first->id}")->assertForbidden();
        $this->actingAs($bursary, 'api')->getJson("/api/v1/exam-clearance/lms-activities?semester_id={$this->first->id}")->assertOk();
        $this->actingAs($bursary, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', $body)->assertForbidden();
        $this->actingAs($bursary, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict-all', ['semester_id' => $this->first->id])->assertForbidden();

        $other = \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other MP']);
        $outsider = $this->staff('admin', $other->id);
        $this->actingAs($outsider, 'api')->getJson("/api/v1/exam-clearance/lms-activities?semester_id={$this->first->id}")->assertForbidden();
        $this->actingAs($outsider, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', $body)->assertForbidden();

        $admin = $this->staff('admin');
        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => [], 'restrict' => true])->assertStatus(422);
        $this->actingAs($admin, 'api')->postJson('/api/v1/exam-clearance/lms-activities/restrict', ['offering_id' => $this->offeringFirst->id, 'cmids' => range(1, 101), 'restrict' => true])->assertStatus(422);
        self::assertSame([], $this->moodle->restrictCalls);
    }
}

/** In-memory Moodle: site info functions, course contents, the plugin function and the group calls the sync service uses. */
class FakeExamLockMoodle extends MoodleApiClient
{
    /** @var list<string> */
    public array $functions = ['core_course_get_contents', 'core_group_get_course_groups', 'core_group_create_groups', 'core_group_add_group_members', 'core_group_delete_group_members'];

    public bool $pluginInstalled = false;

    /** @var array<int, array<int, array<string, mixed>>> */
    public array $contents = [];

    /** @var array<int, int> */
    public array $contentsCalls = [];

    public ?string $contentsError = null;

    /** @var list<array{0: int, 1: int, 2: bool}> */
    public array $restrictCalls = [];

    /** @var list<int> */
    public array $failCmids = [];

    public function getSiteInfo(): array
    {
        $names = $this->functions;
        if ($this->pluginInstalled) {
            $names[] = self::EXAM_LOCK_PLUGIN_FUNCTION;
        }

        return ['sitename' => 'Fake', 'functions' => array_map(fn (string $n) => ['name' => $n, 'version' => '1'], $names)];
    }

    public function getCourseContents(int $courseId, bool $includeContents = false): array
    {
        $this->contentsCalls[$courseId] = ($this->contentsCalls[$courseId] ?? 0) + 1;
        if ($this->contentsError !== null) {
            throw new RuntimeException($this->contentsError);
        }

        return $this->contents[$courseId] ?? [];
    }

    public function setGroupRestriction(int $cmid, int $groupId, bool $restrict): array
    {
        $this->restrictCalls[] = [$cmid, $groupId, $restrict];
        if (in_array($cmid, $this->failCmids, true)) {
            throw new RuntimeException('Moodle API call [local_qverseexamlock_set_group_restriction] returned an error: nopermissions');
        }

        return ['cmid' => $cmid, 'restricted' => $restrict, 'availability' => $restrict ? json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => $groupId]], 'showc' => [true]]) : null];
    }

    public function getCourseGroups(int $moodleCourseId): array
    {
        return [];
    }

    public function createGroups(array $groups): array
    {
        return [['id' => 55, 'courseid' => $groups[0]['courseid'], 'name' => $groups[0]['name']]];
    }

    public function addGroupMembers(array $members): array
    {
        return [];
    }

    public function deleteGroupMembers(array $members): array
    {
        return [];
    }
}
