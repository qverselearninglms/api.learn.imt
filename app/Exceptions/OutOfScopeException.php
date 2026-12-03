<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * BACKEND_DEVIATIONS B11 — the OUT_OF_SCOPE 403 in the agreed contract shape
 * (major-program-scoping/API_CONTRACTS.md §2). `message` keeps the historical
 * "OUT_OF_SCOPE: …" prefix so clients that pattern-match it keep working;
 * `error` and `details` are the new structured fields.
 */
class OutOfScopeException extends HttpException
{
    /** @param list<int> $callerScope */
    public function __construct(string $message, public readonly ?int $requestedMajorProgramId, public readonly array $callerScope)
    {
        parent::__construct(403, $message);
    }

    /** @return array{statusCode: int, error: string, message: string, details: array{requestedMajorProgramId: int|null, callerScope: list<int>}} */
    public function toResponseBody(): array
    {
        return [
            'statusCode' => 403,
            'error' => 'OUT_OF_SCOPE',
            'message' => $this->getMessage(),
            'details' => ['requestedMajorProgramId' => $this->requestedMajorProgramId, 'callerScope' => $this->callerScope],
        ];
    }
}
