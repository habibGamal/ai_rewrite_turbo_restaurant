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

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // The turbo-agent on the shop machine: local HTTP API (loopback only) used by the
    // cloud backup page. The key file is created by the agent, readable by PHP-FPM.
    'turbo_agent' => [
        'base_url' => env('TURBO_AGENT_URL', 'http://127.0.0.1:47200'),
        'key_path' => env('TURBO_AGENT_KEY_PATH', '/etc/turbo-agent/local.key'),
        'timeout' => (int) env('TURBO_AGENT_TIMEOUT', 5),
    ],

    // Draws receipts and barcode labels as images. Empty = the usual install places.
    'wkhtmltoimage' => [
        'path' => env('WKHTMLTOIMAGE_PATH', ''),
    ],

];
