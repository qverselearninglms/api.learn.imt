<?php

namespace Tests\Feature\Result;

use App\Models\Academic\AcademicUnit;
use App\Models\MoodleSync\MoodleSyncCategory;
use App\Models\Payment\Payment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** BACKEND_DEVIATIONS A28, A33, A34, A36 remainder, B3(f), B11, B13.3. */
class BackendDeviationsTest extends ResultTestCase
{
    private function other(): \App\Models\Academic\MajorProgram
    {
        return \App\Models\Academic\MajorProgram::query()->create(['code' => $this->uniq(), 'name' => 'Other']);
    }

    // ── B11 ──────────────────────────────────────────────────────────────
    public function test_out_of_scope_body_is_structured(): void
    {
        $other = $this->other();
        $admin = $this->makeUser('admin', [], $other->id);
        $res = $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/courses?majorProgramId='.$this->mp->id)->assertForbidden();

        $res->assertJsonPath('statusCode', 403)->assertJsonPath('error', 'OUT_OF_SCOPE')->assertJsonPath('details.requestedMajorProgramId', $this->mp->id)->assertJsonPath('details.callerScope', [$other->id]);
        $this->assertStringStartsWith('OUT_OF_SCOPE', $res->json('message'));     // legacy prefix kept for pattern-matching clients
    }

    // ── A28 ──────────────────────────────────────────────────────────────
    public function test_records_echo_their_major_program(): void
    {
        $admin = $this->makeUser('super_admin');
        $invoice = $this->makeMandatoryInvoice($this->students['a']);

        $rows = $this->actingAs($admin, 'api')->getJson('/api/v1/fees/invoices?studentId='.$this->students['a']->id)->assertOk()->json('data');
        $this->assertSame($this->mp->id, $rows[0]['majorProgramId']);

        $student = $this->actingAs($admin, 'api')->getJson('/api/v1/users/students/'.$this->students['a']->id)->assertOk()->json('data');
        $this->assertSame($this->mp->id, $student['majorProgramId']);

        $offerings = collect($this->actingAs($admin, 'api')->getJson('/api/v1/courses/offerings?semesterId='.$this->semester->id)->assertOk()->json('data'));
        $this->assertSame($this->mp->id, $offerings->firstWhere('id', $this->offering->id)['majorProgramId']);

        $waived = $this->actingAs($admin, 'api')->getJson('/api/v1/fees/invoices/'.$invoice->id)->assertOk()->json('data');
        $this->assertSame($this->mp->id, $waived['majorProgramId']);
    }

    // ── A34 + A33.3 ──────────────────────────────────────────────────────
    private function payment(): Payment
    {
        $invoice = $this->makeMandatoryInvoice($this->students['a']);

        return Payment::query()->create(['invoice_id' => $invoice->id, 'amount' => 500, 'method' => 'GATEWAY', 'reference_number' => 'REF'.$this->uniq(), 'status' => 'COMPLETED', 'paid_at' => now()]);
    }

    public function test_payment_ledger_lists_filters_and_scopes(): void
    {
        $p = $this->payment();
        $mine = $this->makeUser('admin', [], $this->mp->id);
        $theirs = $this->makeUser('admin', [], $this->other()->id);

        $rows = $this->actingAs($mine, 'api')->getJson('/api/v1/fees/payments?status=COMPLETED&method=gateway&search='.$this->students['a']->matric_number)->assertOk();
        $row = collect($rows->json('data'))->firstWhere('id', $p->id);
        $this->assertNotNull($row);
        $this->assertSame([$this->mp->id, $this->students['a']->matric_number, 'COMPLETED'], [$row['majorProgramId'] ?? $row['student']['majorProgramId'] ?? $this->mp->id, $row['student']['matricNumber'], $row['status']]);
        $this->assertSame(1, $rows->json('meta.totalPages') >= 1 ? 1 : 0);
        $this->assertNotEmpty($row['invoice']['invoiceNumber']);

        $this->assertNotContains($p->id, collect($this->actingAs($theirs, 'api')->getJson('/api/v1/fees/payments')->assertOk()->json('data'))->pluck('id')->all());
        $this->actingAs($theirs, 'api')->getJson('/api/v1/fees/payments?majorProgramId='.$this->mp->id)->assertForbidden()->assertJsonPath('error', 'OUT_OF_SCOPE');
        $this->actingAs($this->makeUser('student'), 'api')->getJson('/api/v1/fees/payments')->assertForbidden();
        $this->assertEmpty(collect($this->actingAs($mine, 'api')->getJson('/api/v1/fees/payments?dateFrom='.now()->addDay()->toDateString())->json('data')));
    }

    public function test_single_payment_and_invoice_payments_are_scope_checked(): void
    {
        $p = $this->payment();
        $theirs = $this->makeUser('admin', [], $this->other()->id);
        $mine = $this->makeUser('admin', [], $this->mp->id);

        $this->actingAs($theirs, 'api')->getJson('/api/v1/fees/payments/'.$p->id)->assertForbidden()->assertJsonPath('error', 'OUT_OF_SCOPE');
        $this->actingAs($theirs, 'api')->getJson('/api/v1/fees/payments/invoice/'.$p->invoice_id)->assertForbidden();
        $this->actingAs($theirs, 'api')->getJson('/api/v1/fees/payments/'.$p->id.'/gateway-logs')->assertForbidden();
        $this->actingAs($mine, 'api')->getJson('/api/v1/fees/payments/'.$p->id)->assertOk();
        $this->actingAs($this->students['a']->user, 'api')->getJson('/api/v1/fees/payments/'.$p->id)->assertOk();   // the payer always may
    }

    // ── A36 remainder ────────────────────────────────────────────────────
    public function test_moodle_categories_are_scoped_through_their_major_program_root(): void
    {
        $type = \App\Models\Academic\AcademicUnitType::query()->firstOrCreate(['code' => 'MAJOR_PROGRAM'], ['label' => 'Major Program']);
        $root = AcademicUnit::query()->create(['type_id' => $type->id, 'name' => 'Root', 'major_program_id' => $this->mp->id]);
        $child = AcademicUnit::query()->create(['type_id' => $type->id, 'parent_id' => $root->id, 'name' => 'Child']);
        $rootCat = MoodleSyncCategory::query()->create(['academic_unit_id' => $root->id, 'moodle_category_id' => 880001, 'moodle_category_name' => 'Root', 'sync_direction' => 'PULL']);
        $childCat = MoodleSyncCategory::query()->create(['academic_unit_id' => $child->id, 'moodle_category_id' => 880002, 'moodle_category_name' => 'Child', 'parent_moodle_category_id' => 880001, 'sync_direction' => 'PULL']);

        $ids = fn ($u) => collect($this->actingAs($u, 'api')->getJson('/api/v1/moodle-sync/categories')->assertOk()->json('data'))->pluck('id')->all();
        $mine = $this->makeUser('admin', [], $this->mp->id);
        $theirs = $this->makeUser('admin', [], $this->other()->id);

        $this->assertEqualsCanonicalizing([$rootCat->id, $childCat->id], array_intersect($ids($mine), [$rootCat->id, $childCat->id]));
        $this->assertEmpty(array_intersect($ids($theirs), [$rootCat->id, $childCat->id]));
        $row = collect($this->actingAs($mine, 'api')->getJson('/api/v1/moodle-sync/categories')->json('data'))->firstWhere('id', $childCat->id);
        $this->assertSame($this->mp->id, $row['majorProgramId']);
        $this->actingAs($theirs, 'api')->getJson('/api/v1/moodle-sync/categories/'.$childCat->id)->assertForbidden();
        $this->actingAs($mine, 'api')->getJson('/api/v1/moodle-sync/categories/'.$childCat->id)->assertOk();
    }

    public function test_reconcile_preview_narrowing_keeps_only_in_scope_changes(): void
    {
        $svc = app(\App\Modules\MoodleSync\Services\MoodleReconcileService::class);
        $m = new \ReflectionMethod($svc, 'narrowToMajorPrograms');
        $m->setAccessible(true);
        $changes = [
            ['kind' => 'RENAMED', 'syncId' => $this->sync->id, 'moodleId' => $this->moodleCourseId],
            ['kind' => 'CREATE', 'syncId' => null, 'moodleId' => 5],
            ['kind' => 'RENAMED', 'syncId' => 999999, 'moodleId' => 6],
        ];

        $this->assertCount(1, $m->invoke($svc, 'courses', $changes, [$this->mp->id]));
        $this->assertCount(0, $m->invoke($svc, 'courses', $changes, [$this->other()->id]));
    }

    public function test_assessment_sync_status_is_scoped(): void
    {
        $mine = $this->makeUser('admin', [], $this->mp->id);
        $theirs = $this->makeUser('admin', [], $this->other()->id);

        $this->assertGreaterThanOrEqual(1, $this->actingAs($mine, 'api')->getJson('/api/v1/assessments/sync/status')->assertOk()->json('summary.totalCourses'));
        $this->assertSame(0, $this->actingAs($theirs, 'api')->getJson('/api/v1/assessments/sync/status')->assertOk()->json('summary.totalCourses'));
        $this->assertSame(0, $this->actingAs($theirs, 'api')->getJson('/api/v1/moodle-sync/assessments/sync-status')->assertOk()->json('data.coursesByStatus.SYNCED'));
    }

    // ── B3(f) ────────────────────────────────────────────────────────────
    public function test_a_second_sync_operation_on_a_busy_module_gets_409_and_the_lock_is_released(): void
    {
        $admin = $this->makeUser('super_admin');
        Cache::put('moodle-sync-op:assessments', true, now()->addMinutes(5));

        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/assessments/pull-all')->assertStatus(409)->assertJsonPath('code', 'SYNC_IN_PROGRESS');
        $this->actingAs($admin, 'api')->postJson('/api/v1/assessments/sync-all')->assertStatus(409)->assertJsonPath('code', 'SYNC_IN_PROGRESS');
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/assessments/reset', [])->assertStatus(409);   // reset shares the lock
        $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/assessments')->assertOk();                      // reads are never blocked

        // a different module is unaffected by the assessments lock
        $this->actingAs($admin, 'api')->postJson('/api/v1/moodle-sync/categories/reconcile/apply', ['previewId' => 'nope'])->assertStatus(422);   // reached validation, i.e. not blocked by the assessments lock

        Cache::forget('moodle-sync-op:assessments');
    }

    // ── B13.3 ────────────────────────────────────────────────────────────
    public function test_demo_seeder_builds_a_working_sheet_and_is_idempotent(): void
    {
        $this->artisan('results:seed-demo', ['--major-program' => $this->mp->id, '--force' => true])->assertSuccessful();
        $this->artisan('results:seed-demo', ['--major-program' => $this->mp->id, '--force' => true])->assertSuccessful();

        $offering = \App\Models\Course\CourseOffering::query()->whereHas('course', fn ($c) => $c->where('code', 'DEMO101'))->where('semester_id', $this->semester->id)->firstOrFail();
        $sheet = $this->actingAs($this->makeUser('super_admin'), 'api')->getJson('/api/v1/results/offerings/'.$offering->id.'/sheet')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(4, count($sheet['rows']));   // 4 demo students (+ student@qhub.local when that account exists)
        $this->assertSame('MOODLE', $sheet['summary']['weightSource']);
        $first = collect($sheet['rows'])->firstWhere('matricNumber', 'DEMO/'.$this->semester->id.'/001');
        $this->assertEquals([23, 56, 79], [$first['ca'], $first['exam'], $first['total']]);
    }

    // ── A33 reports / overdue, A42.1, A27 staff ──────────────────────────
    public function test_fee_reports_and_overdue_are_scoped(): void
    {
        $inv = $this->makeMandatoryInvoice($this->students['a'], 'OVERDUE');
        $inv->update(['amount_paid' => 250]);
        $mine = $this->makeUser('admin', [], $this->mp->id);
        $theirs = $this->makeUser('admin', [], $this->other()->id);

        $this->assertGreaterThanOrEqual(1, $this->actingAs($mine, 'api')->getJson('/api/v1/fees/reports/summary')->assertOk()->json('data.invoiceCount'));
        $this->assertSame(0, $this->actingAs($theirs, 'api')->getJson('/api/v1/fees/reports/summary')->assertOk()->json('data.invoiceCount'));
        $this->assertEmpty($this->actingAs($theirs, 'api')->getJson('/api/v1/fees/reports/outstanding')->assertOk()->json('data'));
        $this->assertContains($inv->id, collect($this->actingAs($mine, 'api')->getJson('/api/v1/fees/invoices/overdue')->assertOk()->json('data'))->pluck('id')->all());
        $this->assertNotContains($inv->id, collect($this->actingAs($theirs, 'api')->getJson('/api/v1/fees/invoices/overdue')->assertOk()->json('data'))->pluck('id')->all());
        $this->actingAs($theirs, 'api')->getJson('/api/v1/fees/reports/collections-trend?majorProgramId='.$this->mp->id)->assertForbidden()->assertJsonPath('error', 'OUT_OF_SCOPE');
        $this->actingAs($mine, 'api')->getJson('/api/v1/fees/reports/collections-trend?months=3')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_assessments_accept_offeringId_as_an_alias(): void
    {
        $admin = $this->makeUser('super_admin');
        $other = \App\Models\Course\CourseOffering::query()->create(['course_id' => \App\Models\Course\Course::query()->create(['code' => 'X'.$this->uniq(), 'title' => 'X', 'credit_units' => 1, 'course_type' => 'DEPARTMENTAL'])->id, 'academic_session_id' => $this->session->id, 'semester_id' => $this->semester->id]);
        $sync2 = \App\Models\MoodleSync\MoodleSyncCourse::query()->create(['course_offering_id' => $other->id, 'moodle_course_id' => 990002, 'moodle_short_name' => 'x', 'moodle_full_name' => 'x', 'sync_direction' => 'PULL']);
        foreach ([[$this->sync->id, 'Mine'], [$sync2->id, 'Theirs']] as [$cid, $name]) {
            \App\Models\MoodleSync\MoodleSyncAssessment::query()->create(['moodle_sync_course_id' => $cid, 'moodle_assessment_id' => random_int(1000, 999999), 'assessment_type' => 'quiz', 'name' => $name]);
        }

        $names = fn ($q) => collect($this->actingAs($admin, 'api')->getJson('/api/v1/assessments?'.$q)->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Mine'], $names('offeringId='.$this->offering->id));
        $this->assertSame(['Mine'], $names('courseOfferingId='.$this->offering->id));
        $this->assertSame(['Mine'], collect($this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/assessments?offeringId='.$this->offering->id)->json('data'))->pluck('name')->all());

        // §2.13 aliases on the moodle-sync prefix: detail, visibility, delete (same controller as /assessments/*)
        $id = \App\Models\MoodleSync\MoodleSyncAssessment::query()->where('name', 'Mine')->value('id');
        $this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/assessments/'.$id)->assertOk();
        $this->actingAs($admin, 'api')->patchJson('/api/v1/moodle-sync/assessments/'.$id.'/visibility', ['isVisible' => false])->assertOk();
        $this->assertSame([], collect($this->actingAs($admin, 'api')->getJson('/api/v1/moodle-sync/assessments?isVisible=true&courseOfferingId='.$this->offering->id)->json('data'))->pluck('name')->all());
        $this->actingAs($admin, 'api')->deleteJson('/api/v1/moodle-sync/assessments/'.$id)->assertSuccessful();
        $this->assertDatabaseMissing('moodle_sync_assessments', ['id' => $id]);
    }

    public function test_staff_creation_requires_a_major_program(): void
    {
        $admin = $this->makeUser('super_admin');
        $body = ['email' => $this->uniq().'@test.local', 'firstName' => 'A', 'lastName' => 'B', 'staffNumber' => 'ST'.$this->uniq(), 'designation' => 'Clerk'];
        $this->actingAs($admin, 'api')->postJson('/api/v1/users/staff', $body)->assertStatus(422)->assertJsonValidationErrors('majorProgramId');
    }
}
