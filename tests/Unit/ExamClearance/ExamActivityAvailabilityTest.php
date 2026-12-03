<?php

namespace Tests\Unit\ExamClearance;

use App\Modules\ExamClearance\Support\ExamActivityAvailability as A;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Restrict-access state detection for the LMS exam activities checklist — API_CONTRACTS.md §7. */
class ExamActivityAvailabilityTest extends TestCase
{
    public static function cases(): array
    {
        $g = fn (int $id) => ['type' => 'group', 'id' => $id];
        $date = ['type' => 'date', 'd' => '>=', 't' => 1700000000];

        return [
            'restricted, only condition' => [['op' => '&', 'c' => [$g(12)], 'showc' => [true]], A::RESTRICTED],
            'restricted among others' => [['op' => '&', 'c' => [$date, $g(12)], 'showc' => [true, false]], A::RESTRICTED],
            'other group' => [['op' => '&', 'c' => [$g(13)], 'showc' => [true]], A::NOT_RESTRICTED],
            'any group (no id)' => [['op' => '&', 'c' => [['type' => 'group']], 'showc' => [true]], A::NOT_RESTRICTED],
            'negated and' => [['op' => '!&', 'c' => [$g(12)], 'showc' => [true]], A::NOT_RESTRICTED],
            'negated or' => [['op' => '!|', 'c' => [$g(12)], 'show' => true], A::NOT_RESTRICTED],
            'nested only' => [['op' => '&', 'c' => [['op' => '&', 'c' => [$g(12)]]], 'showc' => [true]], A::NOT_RESTRICTED],
            'or with a second branch' => [['op' => '|', 'c' => [$g(12), $date], 'show' => true], A::NOT_RESTRICTED],
            'or with only the group' => [['op' => '|', 'c' => [$g(12)], 'show' => true], A::RESTRICTED],
            'string id' => [['op' => '&', 'c' => [['type' => 'group', 'id' => '12']], 'showc' => [true]], A::RESTRICTED],
            'no children' => [['op' => '&', 'c' => [], 'showc' => []], A::NOT_RESTRICTED],
            'junk root' => [['foo' => 'bar'], A::NOT_RESTRICTED],
        ];
    }

    #[DataProvider('cases')]
    public function test_state(array $tree, string $expected): void
    {
        self::assertSame($expected, A::state(json_encode($tree), 12, true));
    }

    public function test_empty_missing_unreadable_and_no_group(): void
    {
        self::assertSame(A::NOT_RESTRICTED, A::state(null, 12, true));
        self::assertSame(A::NOT_RESTRICTED, A::state('', 12, true));
        self::assertSame(A::UNKNOWN, A::state(null, 12, false));
        self::assertSame(A::UNKNOWN, A::state('{not json', 12, true));
        self::assertSame(A::NO_GROUP_YET, A::state('{"op":"&","c":[{"type":"group","id":12}],"showc":[true]}', null, true));
    }

    public function test_suggested_exam(): void
    {
        self::assertTrue(A::suggestedExam('quiz', 'Week 3 practice'));
        self::assertTrue(A::suggestedExam('assign', 'Final EXAM script'));
        self::assertTrue(A::suggestedExam('assign', 'Mid-semester test'));
        self::assertTrue(A::suggestedExam('assign', 'CBT upload'));
        self::assertFalse(A::suggestedExam('assign', 'Assignment 1'));
    }
}
