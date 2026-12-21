<?php

namespace App\Modules\AI\Services;

/**
 * Prompt size limits per provider (2026-12-09). Free tiers allow few tokens
 * a minute (Groq free: about 8K), so course material, help articles and
 * history are trimmed to fit. 0 / null means no limit (Anthropic).
 */
final class AiLimits
{
    public static function contextChars(): ?int
    {
        $chars = (int) config('ai.context_chars', 0);

        return $chars > 0 ? $chars : null;
    }

    public static function historyMessages(): int
    {
        return max(2, (int) config('ai.history_messages', 12));
    }

    public static function quizBatch(): int
    {
        return max(1, min(10, (int) config('ai.quiz_batch', 10)));
    }

    /**
     * Keep whole items while they fit the context limit; the first item is
     * cut to the limit rather than dropped so there is always something.
     *
     * @template T
     * @param  list<T>  $items
     * @param  callable(T): string  $text
     * @param  callable(T, string): T  $withText
     * @return list<T>
     */
    public static function fit(array $items, callable $text, callable $withText): array
    {
        $limit = self::contextChars();
        if ($limit === null) return $items;
        $kept = []; $used = 0;
        foreach ($items as $item) {
            $length = mb_strlen($text($item));
            if ($used + $length <= $limit) { $kept[] = $item; $used += $length; continue; }
            if ($kept === []) $kept[] = $withText($item, mb_substr($text($item), 0, $limit));
            break;
        }

        return $kept;
    }
}
