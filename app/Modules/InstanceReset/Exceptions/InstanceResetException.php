<?php

namespace App\Modules\InstanceReset\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Instance reset (proposal, 2026-10-05) API_CONTRACTS.md §1.1 — `{ message, code, ...details }`. */
class InstanceResetException extends HttpException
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
