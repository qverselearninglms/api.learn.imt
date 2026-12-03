<?php

namespace App\Modules\LegacyMigration\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Rendered as `{ message, code, ...extra }` (docs/legacy-migration/API_CONTRACT.md). */
class LegacyMigrationException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $extra = [], public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode] + $this->extra, $this->status);
    }
}
