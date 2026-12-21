<?php

return [

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    // TransactPay, the payment gateway (php artisan payments:transactpay-from-env
    // copies these into the TransactPay gateway, encrypted; deploy runs it).
    'transactpay' => [
        'public_key' => env('TRANSACTPAY_PUBLIC_KEY'),
        'secret_key' => env('TRANSACTPAY_SECRET_KEY'),
        'encryption_key' => env('TRANSACTPAY_ENCRYPTION_KEY'),
        'base_url' => env('TRANSACTPAY_BASE_URL'),
        'display_name' => env('TRANSACTPAY_DISPLAY_NAME', 'TransactPay'),
        'make_default' => (bool) env('TRANSACTPAY_MAKE_DEFAULT', true),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

];
