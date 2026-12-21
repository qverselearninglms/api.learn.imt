<?php

namespace App\Modules\AI\Services;

final class AiResult
{
    public function __construct(
        public readonly string $text,
        public readonly string $status,
        public readonly ?int $requestId = null,
        public readonly ?string $message = null,
        public readonly array $usage = [],
    ) {}

    public function blocked(): bool { return str_starts_with($this->status, 'BLOCKED_'); }
}
