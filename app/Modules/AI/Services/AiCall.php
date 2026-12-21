<?php

namespace App\Modules\AI\Services;

use App\Models\User;

/** Data needed for one model request; prompts are deliberately excluded from usage logs. */
final class AiCall
{
    public function __construct(
        public readonly string $feature,
        public readonly User $user,
        public readonly array $messages,
        /** A string (cached as one block) or a list of system text blocks. */
        public readonly string|array $system = '',
        public readonly ?int $courseOfferingId = null,
        public readonly ?int $conversationId = null,
        public readonly ?array $outputFormat = null,
    ) {}
}
