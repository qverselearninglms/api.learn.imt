<?php

return [
    /*
    | Gateway payment safety (2026-10-10).
    |
    | allow_test_gateway: in production, a payment is refused when its gateway
    | is in TEST mode (Credo demo base URL, or environment set to TEST) — a
    | demo checkout moves no real money, yet a "successful" demo payment would
    | mark the invoice PAID. Set PAYMENTS_ALLOW_TEST_GATEWAY=true only while
    | deliberately testing on a production server. Test-mode payments are
    | always tagged payments.is_test_mode.
    */
    'allow_test_gateway' => (bool) env('PAYMENTS_ALLOW_TEST_GATEWAY', false),

    /*
    | Hosts the payer may be sent back to after paying (2026-11-16), besides
    | the host of FRONTEND_URL. Comma-separated, e.g.
    | PAYMENTS_ALLOWED_RETURN_HOSTS=portal.example.edu,admissions.example.edu
    */
    'allowed_return_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('PAYMENTS_ALLOWED_RETURN_HOSTS', ''))))),

    /*
    | Webhook / callback rate limits per IP per minute (2026-11-16). Credo
    | retries a 429, so a burst is delayed, never lost.
    */
    'webhook_rate_per_minute' => (int) env('PAYMENTS_WEBHOOK_RATE', 300),
    'callback_rate_per_minute' => (int) env('PAYMENTS_CALLBACK_RATE', 30),
];
