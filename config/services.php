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

    'inventaris' => [
        'api_key' => env('INVENTARIS_API_KEY', 'pangeran_inventaris_secret_key_2026'),
    ],

    'ecommerce' => [
        'base_url'   => env('ECOMMERCE_API_BASE_URL', 'http://127.0.0.1:8000'),
        'api_key'    => env('ECOMMERCE_API_KEY', env('INVENTARIS_API_KEY', '')),
        'timeout'    => (int) env('ECOMMERCE_API_TIMEOUT', 15),
        'ssl_verify' => (bool) env('ECOMMERCE_SSL_VERIFY', true),
    ],

];
