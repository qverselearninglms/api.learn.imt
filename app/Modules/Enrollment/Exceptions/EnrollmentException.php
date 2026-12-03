<?php

namespace App\Modules\Enrollment\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * B24 — enrolment errors previously carried a plain message with no code
 * (sandbox/session-promotion's shared contract names these exact codes).
 * Answers `{ message, code }`, 422 unless stated.
 */
class EnrollmentException extends HttpException
{
    public function __construct(public readonly string $errorCode, string $message, int $status = 422)
    {
        parent::__construct($status, $message);
    }

    public static function make(string $code, string $message, int $status = 422): self
    {
        return new self($code, $message, $status);
    }
}
