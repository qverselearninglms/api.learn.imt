<?php

namespace Tests\Unit\LegacyMigration;

use App\Modules\LegacyMigration\Support\IssueFix;
use PHPUnit\Framework\TestCase;

class IssueFixTest extends TestCase
{
    private const LOOKUPS = ['database' => 'qverselearning_odl_legacy_copy', 'record' => 'Ada Obi, email ada@example.com', 'studentMatric' => null];

    public function test_a_missing_reg_number_is_fixed_in_the_old_database_row(): void
    {
        $fix = IssueFix::for('NO_REG_NUMBER', 'Students', 'users', '7', [], self::LOOKUPS);

        $this->assertSame('old_database', $fix['where']);
        $this->assertSame('qverselearning_odl_legacy_copy', $fix['database']);
        $this->assertSame('users', $fix['table']);
        $this->assertSame('7', $fix['recordId']);
        $this->assertSame('reg_number', $fix['column']);
        $this->assertSame('Ada Obi, email ada@example.com', $fix['record']);
        $this->assertStringContainsString('Students step again', $fix['steps']);
    }

    public function test_a_defaulted_level_links_to_the_students_edit_dialog(): void
    {
        $fix = IssueFix::for('LEVEL_DEFAULTED', 'Students', 'application_payments', '216', [], ['studentMatric' => 'ESUT/2024/123'] + self::LOOKUPS);

        $this->assertSame('app', $fix['where']);
        $this->assertSame('/admin/users/students?matric=ESUT%2F2024%2F123&edit=1', $fix['link']);
        $this->assertSame('Edit student ESUT/2024/123', $fix['linkLabel']);
    }

    public function test_settings_app_pages_and_information_only(): void
    {
        $this->assertSame('settings', IssueFix::for('MOODLE_AUTO_SYNC_ON', 'Preflight', null, null, [], self::LOOKUPS)['where']);
        $this->assertSame('/admin/academics/academic-year', IssueFix::for('CURRENT_SESSION_NOT_ACTIVE', 'Academic structure', null, null, [], self::LOOKUPS)['link']);
        $this->assertSame('none', IssueFix::for('MERGED_DUPLICATE', 'Students', 'users', '1', [], self::LOOKUPS)['where']);
        $this->assertSame('rerun', IssueFix::for('RECORD_FAILED', 'Students', 'users', '1', [], self::LOOKUPS)['where']);
    }

    public function test_describe_row_names_the_person(): void
    {
        $this->assertSame('Ada Chioma Obi, email ada@example.com, reg number 2024/1', IssueFix::describeRow([
            'first_name' => 'Ada', 'other_names' => 'Chioma', 'surname' => 'Obi', 'email' => 'ada@example.com', 'reg_number' => '2024/1',
        ]));
        $this->assertNull(IssueFix::describeRow(['id' => 3]));
    }
}
