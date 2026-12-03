<?php

namespace App\Modules\MoodleSync\Support;

use App\Models\Academic\Program;

/**
 * A major program's structure profile (major_programs.structure_profile) —
 * which kind of academic node each depth of its Moodle category tree is.
 * Depth 1 = directly under the major program's root category
 * (major_programs.moodle_root_category_id). Category auto-map uses it to
 * classify unmapped categories; without one, auto-map is unavailable for
 * that major program.
 *
 * Shape:
 *   { "levels": [
 *       { "depth": 1, "typeCode": "FACULTY",    "label": "School" },
 *       { "depth": 2, "typeCode": "DEPARTMENT" },
 *       { "depth": 3, "typeCode": "PROGRAM", "namePattern": "^(ND|HND)\\b",
 *         "programs": { "ND": { "programCategory": "NATIONAL_DIPLOMA", "degreeType": "ND", "durationYears": 2, "minCreditUnits": 0 } } },
 *       { "depth": 4, "typeCode": "LEVEL",    "namePattern": "^(ND|HND)\\s*(IV|I{1,3}|[1-4])$" },
 *       { "depth": 5, "typeCode": "SEMESTER", "namePattern": "semester" }
 *   ] }
 *
 * namePattern is a case-insensitive regex WITHOUT delimiters. For PROGRAM,
 * its first capture group (upper-cased) picks the entry in `programs`
 * (falling back to a "DEFAULT" entry if present). For LEVEL, capture groups
 * 1 and 2 build the Level name ("ND" + "2" → "ND II"). For SEMESTER, the
 * term number comes from the name (1st/first → 1, 2nd/second → 2, …).
 */
final class StructureProfile
{
    /** Canonical top-down order; a profile may skip types but never reorder them. */
    public const TYPE_ORDER = ['FACULTY', 'DEPARTMENT', 'PROGRAM', 'LEVEL', 'SEMESTER'];

    public const PRESETS = [
        // Nigerian polytechnic: School → Department → ND/HND → ND I… → 1st/2nd Semester.
        // minCreditUnits 0 = "not set yet"; it is display-only and editable per program.
        'POLYTECHNIC' => [
            'levels' => [
                ['depth' => 1, 'typeCode' => 'FACULTY', 'label' => 'School'],
                ['depth' => 2, 'typeCode' => 'DEPARTMENT', 'label' => 'Department'],
                [
                    'depth' => 3, 'typeCode' => 'PROGRAM', 'label' => 'Programme', 'namePattern' => '^(ND|HND)(\s*\(.*\))?$',
                    'programs' => [
                        'ND' => ['programCategory' => 'NATIONAL_DIPLOMA', 'degreeType' => 'ND', 'durationYears' => 2, 'minCreditUnits' => 0],
                        'HND' => ['programCategory' => 'HIGHER_NATIONAL_DIPLOMA', 'degreeType' => 'HND', 'durationYears' => 2, 'minCreditUnits' => 0],
                    ],
                ],
                // "ND" / "ND (NATIONAL DIPLOMA)" only — never "ND I", which is a level
                // (found live 2026-10-09: under "ND GNS COURSES" the level sits at the programme depth).
                ['depth' => 4, 'typeCode' => 'LEVEL', 'label' => 'Level', 'namePattern' => '^(ND|HND)\s*(IV|I{1,3}|[1-4])$'],
                ['depth' => 5, 'typeCode' => 'SEMESTER', 'label' => 'Semester', 'namePattern' => 'semester'],
            ],
        ],
        // Nigerian university (ESUT ODL, 2026-11-12): Faculty → Department →
        // "Level 100" / "100 Level" / "100L" → 1st/2nd Semester. No programme
        // tier in Moodle; levels map to the portal's "100 Level" etc.
        'UNIVERSITY' => [
            'levels' => [
                ['depth' => 1, 'typeCode' => 'FACULTY', 'label' => 'Faculty'],
                ['depth' => 2, 'typeCode' => 'DEPARTMENT', 'label' => 'Department'],
                ['depth' => 3, 'typeCode' => 'LEVEL', 'label' => 'Level', 'namePattern' => '^(?:level\s*)?([1-7]00)(?:\s*(?:l|level))?$'],
                ['depth' => 4, 'typeCode' => 'SEMESTER', 'label' => 'Semester', 'namePattern' => 'semester'],
            ],
        ],
    ];

    private const ROMAN = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];

    private const TERM_WORDS = ['1st' => 1, 'first' => 1, '2nd' => 2, 'second' => 2, '3rd' => 3, 'third' => 3];

    /** @param array<string, mixed> $profile */
    private function __construct(private readonly array $profile)
    {
    }

    /** @param array<string, mixed>|null $profile Throws \InvalidArgumentException listing every problem. */
    public static function fromArray(?array $profile): self
    {
        $errors = $profile === null ? ['No structure profile is set.'] : self::validate($profile);
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        return new self($profile);
    }

    /**
     * @param array<string, mixed> $profile
     * @return list<string> Human-readable problems; empty = valid.
     */
    public static function validate(array $profile): array
    {
        $levels = $profile['levels'] ?? null;
        if (! is_array($levels) || $levels === []) {
            return ['levels must be a non-empty list.'];
        }

        $errors = [];
        $lastOrder = -1;
        foreach (array_values($levels) as $i => $level) {
            $where = 'levels[' . $i . ']';
            if (($level['depth'] ?? null) !== $i + 1) {
                $errors[] = "$where.depth must be " . ($i + 1) . ' (depths start at 1 with no gaps).';
            }

            $order = array_search($level['typeCode'] ?? null, self::TYPE_ORDER, true);
            if ($order === false) {
                $errors[] = "$where.typeCode must be one of " . implode(', ', self::TYPE_ORDER) . '.';
            } elseif ($order <= $lastOrder) {
                $errors[] = "$where.typeCode {$level['typeCode']} is out of order or repeated (order: " . implode(' → ', self::TYPE_ORDER) . ').';
            } else {
                $lastOrder = $order;
            }

            if (isset($level['namePattern']) && (! is_string($level['namePattern']) || @preg_match(self::regex($level['namePattern']), '') === false)) {
                $errors[] = "$where.namePattern is not a valid regular expression.";
            }

            if (($level['typeCode'] ?? null) === 'PROGRAM') {
                $programs = $level['programs'] ?? null;
                if (! is_array($programs) || $programs === []) {
                    $errors[] = "$where.programs must map a name-pattern match (e.g. \"ND\") to program defaults.";
                    continue;
                }
                foreach ($programs as $key => $spec) {
                    if (! in_array($spec['programCategory'] ?? null, Program::CATEGORIES, true)) {
                        $errors[] = "$where.programs.$key.programCategory must be one of " . implode(', ', Program::CATEGORIES) . '.';
                    }
                    if (! is_string($spec['degreeType'] ?? null) || $spec['degreeType'] === '' || strlen($spec['degreeType']) > 30) {
                        $errors[] = "$where.programs.$key.degreeType must be 1–30 characters.";
                    }
                    if (! is_int($spec['durationYears'] ?? null) || $spec['durationYears'] < 1 || $spec['durationYears'] > 10) {
                        $errors[] = "$where.programs.$key.durationYears must be an integer from 1 to 10.";
                    }
                    if (! is_int($spec['minCreditUnits'] ?? null) || $spec['minCreditUnits'] < 0) {
                        $errors[] = "$where.programs.$key.minCreditUnits must be an integer of 0 or more.";
                    }
                }
            }
        }

        return $errors;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->profile;
    }

    /** @return array<string, mixed>|null The profile entry for this depth, or null if the tree is deeper than the profile. */
    public function levelForDepth(int $depth): ?array
    {
        return $this->profile['levels'][$depth - 1] ?? null;
    }

    /**
     * Matches a category name against a profile entry's namePattern.
     *
     * @param array<string, mixed> $level
     * @return array<int, string>|null Capture groups on a match; [] when the entry has no pattern; null on no match.
     */
    public function match(array $level, string $name): ?array
    {
        if (! isset($level['namePattern'])) {
            return [];
        }

        return preg_match(self::regex($level['namePattern']), self::normalizeName($name), $m) === 1 ? $m : null;
    }

    /**
     * When a name doesn't fit its own depth, a DEEPER profile entry whose
     * name pattern it matches. Real trees skip levels: a General Studies
     * branch is Division → "ND GNS COURSES" → "ND I" → "1st Semester", with no
     * programme, so "ND I" sits at the programme depth. Only entries with a
     * namePattern can be matched this way.
     *
     * @return array{0: array<string, mixed>, 1: array<int, string>}|null [profile entry, captures]
     */
    public function deeperMatch(int $depth, string $name): ?array
    {
        foreach (array_slice($this->profile['levels'], $depth) as $level) {
            if (isset($level['namePattern']) && ($captures = $this->match($level, $name)) !== null) {
                return [$level, $captures];
            }
        }

        return null;
    }

    /**
     * A Moodle category name as a person would read it — what patterns are
     * matched against and entities are named from. Decodes HTML entities
     * ("&amp;" → "&"), drops leading tags in brackets ("(PT) ",
     * "(PT-COM-SCI-ND1) ") and ordering numbers ("00 "), and collapses
     * spaces. Found live 2026-10-09 in the Part-Time tree.
     */
    public static function normalizeName(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = preg_replace('/^\s*(\([^)]*\)\s*)+/u', '', $name);
        // ...but not a level number: "100 Level" / "100 L" keep their 100.
        $name = preg_replace('/^\s*\d+[\s.\-_)]+(?!(?:level|l)\b)/iu', '', $name);
        $name = trim(preg_replace('/\s+/u', ' ', $name));

        return $name;
    }

    /**
     * @param array<string, mixed> $level A PROGRAM entry.
     * @param array<int, string> $captures
     * @return array{0: string, 1: array<string, mixed>}|null [programKey, spec]
     */
    public function programSpec(array $level, array $captures): ?array
    {
        $key = strtoupper(trim($captures[1] ?? ''));
        $programs = $level['programs'] ?? [];

        if ($key !== '' && isset($programs[$key])) {
            return [$key, $programs[$key]];
        }

        return isset($programs['DEFAULT']) ? ['DEFAULT', $programs['DEFAULT']] : null;
    }

    /**
     * "ND" + "2" → "ND II"; "HND" + "ii" → "HND II"; a university level
     * number alone ("100", from "Level 100") → "100 Level", the name the
     * portal's levels use. Null if the captures can't form a level name.
     */
    public static function levelName(array $captures): ?string
    {
        $prefix = strtoupper(trim($captures[1] ?? ''));
        $grade = strtoupper(trim($captures[2] ?? ''));
        if ($grade === '' && preg_match('/^[1-7]00$/', $prefix) === 1) {
            return $prefix . ' Level';
        }
        if ($prefix === '' || $grade === '') {
            return null;
        }

        return $prefix . ' ' . (ctype_digit($grade) ? (self::ROMAN[(int) $grade] ?? $grade) : $grade);
    }

    /** "1st Semester" / "First Semester" → 1; "Second Semester" → 2. Null if no term word is found. */
    public static function termNumber(string $name): ?int
    {
        $name = self::normalizeName($name);
        if (preg_match('/\b(1st|first|2nd|second|3rd|third)\b/i', $name, $m) === 1) {
            return self::TERM_WORDS[strtolower($m[1])];
        }

        return preg_match('/\bsemester\s*([1-3])\b/i', $name, $m) === 1 ? (int) $m[1] : null;
    }

    private static function regex(string $pattern): string
    {
        return '/' . str_replace('/', '\/', $pattern) . '/iu';
    }
}
