<?php

namespace App\Modules\Fee\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Payment routing (proposal, 2026-09-29) error codes: `{ message, code, ...details }`, 422 unless stated. */
class PaymentRoutingException extends HttpException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly array $details = [], int $status = 422)
    {
        parent::__construct($status, $message);
    }

    public static function make(string $code, string $message, array $details = [], int $status = 422): self
    {
        return new self($code, $message, $details, $status);
    }
}
