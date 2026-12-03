<?php

namespace Tests\Unit\User;

use App\Modules\User\Support\StudentListEmpty;
use PHPUnit\Framework\TestCase;

class StudentListEmptyTest extends TestCase
{
    public function test_student_users_without_student_records_point_at_the_students_step(): void
    {
        $why = StudentListEmpty::describe(0, 120, null, null, 0);

        $this->assertSame('NO_STUDENT_RECORDS', $why['reasonCode']);
        $this->assertStringContainsString('120 user account(s)', $why['reason']);
        $this->assertSame('/admin/configurations/legacy-migration', $why['fixLink']);
    }

    public function test_no_students_at_all(): void
    {
        $this->assertSame('NO_STUDENTS', StudentListEmpty::describe(0, 0, null, null, 0)['reasonCode']);
    }

    public function test_scoped_admin_is_told_what_they_are_limited_to(): void
    {
        $why = StudentListEmpty::describe(40, 40, ['Degree'], 'major programme', 5);

        $this->assertSame('OUT_OF_SCOPE', $why['reasonCode']);
        $this->assertStringContainsString('Degree', $why['reason']);
        $this->assertStringContainsString('5 of them have no programme', $why['reason']);
    }

    public function test_a_selected_tab_is_a_filter_not_a_scope(): void
    {
        $why = StudentListEmpty::filtered(40, 'Diploma');

        $this->assertSame('FILTERED_OUT', $why['reasonCode']);
        $this->assertStringContainsString('(Diploma)', $why['reason']);
    }
}
