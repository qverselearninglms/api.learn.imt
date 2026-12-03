<?php

namespace App\Modules\Result\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Contract C7: state/permission conflicts answer `{ message, code }` (409 unless stated). */
class ResultException extends HttpException
{
    public function __construct(public readonly string $errorCode, string $message, int $status = 409)
    {
        parent::__construct($status, $message);
    }

    public static function make(string $code, string $message, int $status = 409): self
    {
        return new self($code, $message, $status);
    }
}
