<?php

namespace App\Modules\Fee\Exceptions;

use RuntimeException;

/**
 * A gateway API call that got an HTTP error back (2026-10-13). Still a
 * RuntimeException, so every existing catch keeps working; carries the status
 * and the gateway's own short message so callers can tell "keys rejected"
 * (401/403) from "reached the gateway, it said no" (e.g. 404 not found).
 */
class GatewayHttpException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly ?string $gatewayMessage = null)
    {
        parent::__construct($message);
    }

    public function isAuthFailure(): bool
    {
        return in_array($this->status, [401, 403], true);
    }
}
