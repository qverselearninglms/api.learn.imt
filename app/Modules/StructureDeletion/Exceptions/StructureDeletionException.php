<?php

namespace App\Modules\StructureDeletion\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Smart delete (docs/structure-deletion/API_CONTRACT.md "Errors") —
 * rendered by App\Exceptions\Handler as `{ message, code, details }`, the
 * same shape as InstanceResetException.
 */
class StructureDeletionException extends HttpException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [], int $status = 409)
    {
        parent::__construct($status, $message);
    }

    public static function make(string $code, string $message, array $details = [], int $status = 409): self
    {
        return new self($code, $message, $details, $status);
    }
}
