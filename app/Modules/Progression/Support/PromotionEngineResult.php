<?php

namespace App\Modules\Progression\Support;

final class PromotionEngineResult
{
    /** @param list<string> $exceptionCodes */
    public function __construct(
        public readonly string $outcome,
        /** 'NONE' | 'SAME' | 'NEXT' — the caller resolves this to a real level id (SAME = current, NEXT = nextLevelId). */
        public readonly string $levelStrategy,
        public readonly array $exceptionCodes,
    ) {
    }

    public function hasException(string $code): bool
    {
        return in_array($code, $this->exceptionCodes, true);
    }
}
