<?php

namespace Tests\Unit\MoodleSync;

use App\Modules\MoodleSync\Support\CourseSync;
use PHPUnit\Framework\TestCase;

/** 2026-12-21: the institution prefix on an LMS short name is ignored, and nothing else is cut off. */
class CourseSyncKeyTest extends TestCase
{
    public function test_the_institution_prefix_is_ignored(): void
    {
        $this->assertSame('CSC112', CourseSync::key('IMT-CSC 112'));
        $this->assertSame('CSC112', CourseSync::key('IMTCSC112'));
        $this->assertSame('CSC112', CourseSync::key('imt-csc 112'));
        $this->assertSame('CSC112', CourseSync::key('ESUT-CSC 112'));
        $this->assertSame('CSC112', CourseSync::key('CSC 112'));
    }

    public function test_a_code_without_a_known_prefix_keeps_every_letter(): void
    {
        // Only listed prefixes are dropped: a "drop any four letters" rule made ABCD-CSC 112 match CSC 112.
        $this->assertSame('ABCDCSC112', CourseSync::key('ABCD-CSC 112'));
        $this->assertSame('MATH112', CourseSync::key('MATH 112'));
        $this->assertSame('GST101', CourseSync::key('GST 101'));
    }
}
