<?php

namespace Tests\Unit\MoodleSync;

use App\Modules\MoodleSync\Support\StructureProfile;
use PHPUnit\Framework\TestCase;

/** 2026-11-12: ESUT's Moodle is Faculty → Department → "Level 100" → "1st Semester"; only a polytechnic preset existed. */
class StructureProfileUniversityTest extends TestCase
{
    public function test_university_preset_is_valid(): void
    {
        $this->assertSame([], StructureProfile::validate(StructureProfile::PRESETS['UNIVERSITY']));
    }

    /** @dataProvider levelNames */
    public function test_level_categories_map_to_portal_level_names(string $moodleName, ?string $portalLevel): void
    {
        $profile = StructureProfile::fromArray(StructureProfile::PRESETS['UNIVERSITY']);
        $captures = $profile->match($profile->levelForDepth(3), $moodleName);

        $this->assertSame($portalLevel, $captures === null ? null : StructureProfile::levelName($captures));
    }

    public static function levelNames(): array
    {
        return [
            ['Level 100', '100 Level'],
            ['100 Level', '100 Level'],
            ['300L', '300 Level'],
            ['(PT) 200 Level', '200 Level'],
            ['Economics', null],
            ['1st Semester', null],
        ];
    }

    public function test_semesters_and_existing_behaviour_are_unchanged(): void
    {
        $this->assertSame(1, StructureProfile::termNumber('1st Semester'));
        $this->assertSame(2, StructureProfile::termNumber('2nd semester'));
        $this->assertSame('ND II', StructureProfile::levelName(['ND 2', 'ND', '2']));
        $this->assertSame('Faculty of Arts', StructureProfile::normalizeName('00 Faculty of Arts'));
    }
}
