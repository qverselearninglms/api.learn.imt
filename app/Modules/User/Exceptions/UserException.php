<?php

namespace App\Modules\User\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Backend brief item 1 (2026-09-28): a student could change their own
 * `status` (DEFERRED, WITHDRAWN, ...) or `currentLevelId` through the
 * self-service PATCH /users/students/{id} — academic decisions with real
 * approval chains, fee and enrolment consequences, with no review at all.
 */
class UserException extends HttpException
{
    public function __construct(public readonly string $errorCode, string $message, int $status = 403)
    {
        parent::__construct($status, $message);
    }

    public static function make(string $code, string $message, int $status = 403): self
    {
        return new self($code, $message, $status);
    }
}
