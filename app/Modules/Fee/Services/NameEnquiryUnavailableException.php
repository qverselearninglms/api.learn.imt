<?php

namespace App\Modules\Fee\Services;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * API_CONTRACTS.md §4 — "502 NAME_ENQUIRY_UNAVAILABLE when no enabled
 * gateway can do the enquiry." That's always true right now: no verified
 * Credo/FCMB account-resolve endpoint exists in this codebase (see
 * BankListService's docblock for the same reasoning on the bank list).
 * This is the spec's own documented path for that exact situation, not a
 * workaround — swap BankAccountNameEnquiryService's one method for a real
 * gateway call once an endpoint is confirmed, and this exception stops
 * being reachable on its own.
 */
class NameEnquiryUnavailableException extends HttpException
{
    public function __construct()
    {
        parent::__construct(502, 'No enabled gateway can resolve a bank account name right now.');
    }
}
