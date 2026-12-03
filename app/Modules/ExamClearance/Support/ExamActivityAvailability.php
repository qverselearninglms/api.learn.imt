<?php

namespace App\Modules\ExamClearance\Support;

/**
 * Reads a Moodle course module's `availability` JSON (Restrict access) and
 * says whether it is locked to the offering's "Exam cleared" group —
 * API_CONTRACTS.md §7. Defensive: anything unexpected is "not restricted"
 * rather than an error, except JSON that can't be read at all (UNKNOWN).
 *
 * RESTRICTED needs a top-level, non-negated `{"type":"group","id":G}`:
 * - root `&` → any top-level child is that condition;
 * - root `|` → that condition is the only child (with a second branch anyone
 *   could pass the other branch);
 * - root `!&` / `!|` (negated), a group condition only inside a nested tree,
 *   another group, or "any group" (no id) → NOT_RESTRICTED.
 */
final class ExamActivityAvailability
{
    public const RESTRICTED = 'RESTRICTED';
    public const NOT_RESTRICTED = 'NOT_RESTRICTED';
    public const NO_GROUP_YET = 'NO_GROUP_YET';
    public const UNKNOWN = 'UNKNOWN';

    /**
     * @param bool $known false when Moodle didn't return the module's availability (token lacks the capability)
     */
    public static function state(?string $availability, ?int $groupId, bool $known): string
    {
        if ($groupId === null || $groupId <= 0) {
            return self::NO_GROUP_YET;
        }
        if (! $known) {
            return self::UNKNOWN;
        }
        if ($availability === null || trim($availability) === '') {
            return self::NOT_RESTRICTED;
        }

        $tree = json_decode($availability, true);
        if (! is_array($tree)) {
            return self::UNKNOWN;
        }

        return self::isRestrictedTo($tree, $groupId) ? self::RESTRICTED : self::NOT_RESTRICTED;
    }

    /** @param array<mixed> $tree decoded availability root */
    public static function isRestrictedTo(array $tree, int $groupId): bool
    {
        $op = $tree['op'] ?? null;
        $children = $tree['c'] ?? null;
        if (! is_string($op) || ! is_array($children)) {
            return false;
        }

        $matches = array_filter($children, fn ($child) => self::isGroupCondition($child, $groupId));

        return match ($op) {
            '&' => $matches !== [],
            '|' => count($children) === 1 && $matches !== [],
            default => false, // '!&', '!|' and anything unknown
        };
    }

    private static function isGroupCondition(mixed $node, int $groupId): bool
    {
        return is_array($node)
            && ($node['type'] ?? null) === 'group'
            && isset($node['id'])
            && is_numeric($node['id'])
            && (int) $node['id'] === $groupId;
    }

    /** Quizzes, and assignments whose name looks like an exam/test/CBT. */
    public static function suggestedExam(string $modname, string $name): bool
    {
        return $modname === 'quiz' || preg_match('/exam|test|cbt/i', $name) === 1;
    }
}
