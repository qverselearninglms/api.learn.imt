<?php

namespace Tests\Unit\LegacyMigration;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Modules\LegacyMigration\Support\RunContext;
use Tests\TestCase;

class RunContextSkipReasonTest extends TestCase
{
    private function context(): RunContext
    {
        $run = new LegacyMigrationRun();
        $run->id = 999999;
        $run->step = 'students';

        return new RunContext($run);
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/legacy-migration/runs/999999.log'));
        parent::tearDown();
    }

    public function test_skip_counts_the_record_and_tallies_its_reason(): void
    {
        $ctx = $this->context();
        $ctx->skip('student', 'Already migrated in an earlier run.');
        $ctx->skip('student', 'Already migrated in an earlier run.');
        $ctx->skip('student', 'Same student as an application_payments record.');
        $ctx->count('student', 'created');

        $c = $ctx->counts()['student'];
        $this->assertSame(3, $c['skipped']);
        $this->assertSame(1, $c['created']);
        $this->assertSame([
            'Already migrated in an earlier run.' => 2,
            'Same student as an application_payments record.' => 1,
        ], $c['skipReasons']);
    }

    public function test_entities_without_skips_have_no_reasons(): void
    {
        $ctx = $this->context();
        $ctx->count('course', 'created', 4);

        $this->assertArrayNotHasKey('skipReasons', $ctx->counts()['course']);
    }

    public function test_a_failure_is_tallied_by_the_code_of_its_issue(): void
    {
        $ctx = $this->context();
        $ctx->error('MATRIC_TAKEN', 'student', null, null, 'Taken.');
        $ctx->count('student', 'failed');
        $ctx->error('MATRIC_TAKEN', 'student', null, null, 'Taken.');
        $ctx->count('student', 'failed');
        $ctx->count('student', 'failed');   // no issue raised before it

        $c = $ctx->counts()['student'];
        $this->assertSame(3, $c['failed']);
        $this->assertSame(['MATRIC_TAKEN' => 2, 'UNKNOWN' => 1], $c['failReasons']);
    }

    public function test_a_failure_whose_issue_was_marked_handled_is_a_skip(): void
    {
        $ctx = $this->context();
        $handled = new \ReflectionProperty(RunContext::class, 'handled');
        $handled->setValue($ctx, ['NO_REG_NUMBER|users|7' => true]);

        $ctx->error('NO_REG_NUMBER', 'student', 'users', 7, 'No reg number.');
        $ctx->count('student', 'failed');
        $ctx->error('NO_REG_NUMBER', 'student', 'users', 8, 'No reg number.');
        $ctx->count('student', 'failed');

        $c = $ctx->counts()['student'];
        $this->assertSame(1, $c['failed']);
        $this->assertSame(['NO_REG_NUMBER' => 1], $c['failReasons']);
        $this->assertSame(1, $c['skipped']);
        $this->assertSame(['Left out: its NO_REG_NUMBER issue was marked handled in an earlier run.' => 1], $c['skipReasons']);
        $this->assertSame(1, $ctx->issueCounts()['error']);
    }
}
