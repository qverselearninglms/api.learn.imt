<?php

namespace Tests\Unit\MoodleSync;

use App\Modules\MoodleSync\Support\MoodleUserSkip;
use PHPUnit\Framework\TestCase;

class MoodleUserSkipTest extends TestCase
{
    public function test_no_moodle_role(): void
    {
        $why = MoodleUserSkip::describe(null, 'a@x.com', null, false);

        $this->assertSame('NO_ROLE', $why['reasonCode']);
        $this->assertNull($why['fixLink']);
    }

    public function test_same_username_with_another_email_names_both_emails(): void
    {
        $why = MoodleUserSkip::describe('student', 'old@x.com', ['email' => 'new@x.com', 'name' => 'Ada Obi'], true);

        $this->assertSame('EMAIL_DIFFERS', $why['reasonCode']);
        $this->assertStringContainsString('new@x.com', $why['fix']);
        $this->assertStringContainsString('old@x.com', $why['fix']);
    }

    public function test_in_the_old_portal_but_not_imported_points_to_the_migration(): void
    {
        $why = MoodleUserSkip::describe('student', 'a@x.com', null, true);

        $this->assertSame('NOT_MIGRATED', $why['reasonCode']);
        $this->assertSame('/admin/configurations/legacy-migration', $why['fixLink']);
    }

    public function test_nobody_has_the_email_fix_depends_on_the_role(): void
    {
        $this->assertSame('/admin/users/students', MoodleUserSkip::describe('student', 'a@x.com', null, false)['fixLink']);
        $this->assertSame('/admin/users/tutors', MoodleUserSkip::describe('teacher', 'a@x.com', null, false)['fixLink']);
        $this->assertStringContainsString('Create tutor accounts', MoodleUserSkip::describe('editingteacher', 'a@x.com', null, false)['fix']);
        $this->assertSame('/admin/users/staff', MoodleUserSkip::describe('manager', 'a@x.com', null, false)['fixLink']);
        $this->assertSame('NO_PORTAL_ACCOUNT', MoodleUserSkip::describe('student', 'a@x.com', null, false)['reasonCode']);
    }

    public function test_no_course_but_in_the_old_portal_is_not_a_guest(): void
    {
        $why = MoodleUserSkip::describe(null, 'a@x.com', null, true);

        $this->assertSame('NO_COURSE_YET', $why['reasonCode']);
        $this->assertSame('/admin/configurations/legacy-migration', $why['fixLink']);
    }

    public function test_already_in_the_portal_with_no_course_is_linked_not_migrated_again(): void
    {
        $why = MoodleUserSkip::describe(null, 'A@x.com ', null, true, 42);

        $this->assertSame('IN_PORTAL_NO_COURSE', $why['reasonCode']);
        $this->assertSame('VALID', $why['suggestedAction']);
        $this->assertSame('a@x.com', $why['portalEmail']);
        $this->assertStringContainsString('#42', $why['reason']);
    }

    public function test_every_reason_suggests_an_action(): void
    {
        $this->assertSame('VALID', MoodleUserSkip::describe(null, 'a@x.com', null, true)['suggestedAction']);
        $this->assertSame('NONE', MoodleUserSkip::describe(null, 'a@x.com', null, false)['suggestedAction']);
        $this->assertSame('VALID', MoodleUserSkip::describe('student', 'a@x.com', null, true)['suggestedAction']);
        $this->assertSame('CREATE_TUTOR', MoodleUserSkip::describe('editingteacher', 'a@x.com', null, false)['suggestedAction']);
        $this->assertSame('NONE', MoodleUserSkip::describe('student', 'a@x.com', null, false)['suggestedAction']);
        $this->assertNull(MoodleUserSkip::describe('student', 'a@x.com', null, false)['portalEmail']);

        $differs = MoodleUserSkip::describe('student', 'new@x.com', ['email' => 'Old@x.com', 'name' => 'Ada'], false);
        $this->assertSame('LINK', $differs['suggestedAction']);
        $this->assertSame('old@x.com', $differs['portalEmail']);
    }

    public function test_lms_only_with_a_reg_number_username_suggests_student(): void
    {
        $why = MoodleUserSkip::describe(null, 'a@gmali.com', null, false, null, '2026345390');
        $this->assertSame('LMS_ONLY_REG_NUMBER', $why['reasonCode']);
        $this->assertSame('STUDENT', $why['suggestedAction']);

        $this->assertSame('NO_ROLE', MoodleUserSkip::describe(null, 'guest@x', null, false, null, 'guest')['reasonCode']);
    }
}
