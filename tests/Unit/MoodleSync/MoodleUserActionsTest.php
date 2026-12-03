<?php

namespace Tests\Unit\MoodleSync;

use App\Modules\MoodleSync\Support\MoodleUserActions;
use PHPUnit\Framework\TestCase;

class MoodleUserActionsTest extends TestCase
{
    public function test_actions_typed_by_people_are_understood(): void
    {
        $this->assertSame('LINK', MoodleUserActions::normalise(' link '));
        $this->assertSame('MIGRATE', MoodleUserActions::normalise('Migrate'));
        $this->assertSame('MIGRATE', MoodleUserActions::normalise('import'));
        $this->assertSame('CREATE_TUTOR', MoodleUserActions::normalise('create tutor'));
        $this->assertSame('CREATE_TUTOR', MoodleUserActions::normalise('Create-Tutor'));
        $this->assertSame('NONE', MoodleUserActions::normalise(''));
        $this->assertSame('NONE', MoodleUserActions::normalise(null));
        $this->assertSame('NONE', MoodleUserActions::normalise('skip'));
        $this->assertSame('DELETE', MoodleUserActions::normalise('Delete'));
        $this->assertSame('DELETE', MoodleUserActions::normalise('remove'));
        $this->assertSame('VALID', MoodleUserActions::normalise('valid '));
        $this->assertSame('VALID', MoodleUserActions::normalise('enrol'));
        $this->assertSame('CREATE_TUTOR', MoodleUserActions::normalise('TUTOR'));
        $this->assertSame('NONE', MoodleUserActions::normalise('Ignore'));
        $this->assertNull(MoodleUserActions::normalise('archive'));
    }

    public function test_student_action_and_reg_numbers(): void
    {
        $this->assertSame('STUDENT', MoodleUserActions::normalise('student'));
        $this->assertTrue(MoodleUserActions::looksLikeRegNumber('2026345390'));
        $this->assertFalse(MoodleUserActions::looksLikeRegNumber('guest'));
        $this->assertFalse(MoodleUserActions::looksLikeRegNumber('chinweuba'));
    }
}
