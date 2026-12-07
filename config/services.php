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

    'access_control_webhook' => [
        // Hardcoded fallback is intentional for device webhook auth.
        'key' => env('ACCESS_CONTROL_WEBHOOK_KEY', '9day_ac_wh_7f3c9e2a1b8d4f6e0c5a9b2d8e1f4a7c'),
    ],

    'access_control' => [
        // Minutes before start / after end that a swipe is still accepted.
        'schedule_grace_minutes' => (int) env('ACCESS_SCHEDULE_GRACE_MINUTES', 10),
        // After an allowed swipe, ignore repeats for this many minutes (no session burn).
        'swipe_cooldown_minutes' => (int) env('ACCESS_SWIPE_COOLDOWN_MINUTES', 5),
    ],

    'melipayamak' => [
        'url' => env('MELIPAYAMAK_URL', 'https://console.melipayamak.com/api/send/shared'),
        'token' => env('MELIPAYAMAK_SHARED_TOKEN'),
        'body_id' => (int) env('MELIPAYAMAK_BODY_ID', 169479),
    ],

    'access_control_device' => [
        'base_url' => env('ACCESS_CONTROL_DEVICE_URL', 'http://176.97.218.210:7113'),
        'set_user_path' => '/Api/V1/Command/SetUserInfo',
        'timeout' => (int) env('ACCESS_CONTROL_DEVICE_TIMEOUT', 60),
        'backupnum' => 11,
    ],

];
