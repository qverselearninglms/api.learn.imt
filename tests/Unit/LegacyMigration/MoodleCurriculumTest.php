<?php

namespace Tests\Unit\LegacyMigration;

use App\Modules\LegacyMigration\Support\MoodleCurriculum;
use PHPUnit\Framework\TestCase;

class MoodleCurriculumTest extends TestCase
{
    public function test_level_semester_and_department_are_read_from_the_category_path(): void
    {
        $p = MoodleCurriculum::fromPath(['ODL Programs', 'Social Sciences', 'Economics', 'Level 100', '2nd Semester']);

        $this->assertSame(100, $p['level']);
        $this->assertSame(2, $p['semester']);
        $this->assertSame('Economics', $p['department']);
        $this->assertSame('ODL Programs / Social Sciences / Economics / Level 100 / 2nd Semester', $p['path']);
    }

    public function test_lowercase_semester_and_level_suffix_forms(): void
    {
        $p = MoodleCurriculum::fromPath(['ODL Programs', 'Social Sciences', 'Economics', '300 Level', '1st semester']);

        $this->assertSame(300, $p['level']);
        $this->assertSame(1, $p['semester']);
        $this->assertSame('Economics', $p['department']);
    }

    public function test_a_course_outside_the_structure_has_no_placement(): void
    {
        $p = MoodleCurriculum::fromPath(['Miscellaneous']);

        $this->assertNull($p['level']);
        $this->assertNull($p['semester']);
        $this->assertNull($p['department']);
    }

    public function test_codes_match_regardless_of_case_spaces_and_dashes(): void
    {
        $this->assertSame(MoodleCurriculum::key('ESUT-ECO 114'), MoodleCurriculum::key('ESUT-Eco 114'));
        $this->assertSame(MoodleCurriculum::key('Eco 301'), MoodleCurriculum::key('ECO301'));
    }

    public function test_credit_units_come_from_the_summary_marker(): void
    {
        $this->assertSame(3, MoodleCurriculum::creditUnits('<p>Intro</p><p>CU: 3</p>'));
        $this->assertNull(MoodleCurriculum::creditUnits(''));
    }
}
