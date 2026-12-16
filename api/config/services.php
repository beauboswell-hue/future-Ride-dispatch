<?php

return [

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
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'sendgrid' => [
        'api_key' => env('SENDGRID_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY', env('STRIPE_API_KEY')),
        'secret' => env('STRIPE_SECRET', env('STRIPE_API_SECRET')),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'callpromn' => [
        'api_key' => env('CALLPROMN_API_KEY', ''),
        'from' => env('CALLPROMN_FROM', ''),
        'base_url' => env('CALLPROMN_BASE_URL', 'https://api.messagepro.mn' ),
    ],

    // A2A (Agent2Agent) partner endpoint. Production runs the image's config files (only api/app is
    // bind-mounted), so A2ABookingService falls back to env() for each of these.
    'a2a' => [
        'api_keys'     => env('A2A_API_KEYS', ''),     // "partner:key,partner2:key2" (keys >= 24 chars)
        'company_uuid' => env('A2A_COMPANY_UUID'),     // default: Future Limo
        'public_url'   => env('A2A_PUBLIC_URL', 'https://console.futurelimo.website'),
    ],

    // MCP server (POST /mcp): internal team keys, "name:key,name2:key2" (keys >= 24 chars).
    'mcp' => [
        'dispatch_keys' => env('MCP_DISPATCH_KEYS', ''),
    ],

    // Dispatch-team SMS recipients ("+1XXXXXXXXXX:Name,..."); read via env() fallback in production.
    'dispatch' => [
        'alert_phones' => env('DISPATCH_ALERT_PHONES', ''),
    ],
];
