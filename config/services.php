<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // where profiles are fetched from: 'fake' is our own FakeUpstreamController (tests and the workload),
    // 'live' is onlyfans.com itself
    'upstream' => [
        'driver' => env('UPSTREAM_DRIVER', 'fake'),
        'url' => env('UPSTREAM_URL', 'http://127.0.0.1:8000/fake-upstream'),
        'live_url' => env('UPSTREAM_LIVE_URL', 'https://onlyfans.com/api2/v2'),
        // request headers for the live call as JSON, copied from your own browser; never commit them
        'live_headers' => json_decode((string) env('UPSTREAM_LIVE_HEADERS', '{}'), true) ?: [],
    ],

];
