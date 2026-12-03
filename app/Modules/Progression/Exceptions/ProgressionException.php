<?php

namespace App\Modules\Progression\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Session promotion (A47) error codes: `{ message, code, ...context }`, 422 unless stated. */
class ProgressionException extends HttpException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $context = [], int $status = 422)
    {
        parent::__construct($status, $message);
    }

    public static function make(string $code, string $message, array $context = [], int $status = 422): self
    {
        return new self($code, $message, $context, $status);
    }
}
