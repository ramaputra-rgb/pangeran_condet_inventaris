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

    // Notifikasi WhatsApp ke admin via Fonnte (https://fonnte.com)
    'fonnte' => [
        'enabled' => (bool) env('FONNTE_ENABLED', false),
        'token'   => env('FONNTE_TOKEN', ''),
        // Nomor admin tujuan, pisahkan dengan koma. Contoh: 081234567890,081298765432
        'targets' => env('FONNTE_ADMIN_TARGETS', ''),
        'url'     => env('FONNTE_API_URL', 'https://api.fonnte.com/send'),
        'timeout' => (int) env('FONNTE_TIMEOUT', 10),
    ],

    // Notifikasi Telegram ke admin via Bot API resmi (cadangan WhatsApp)
    'telegram' => [
        'enabled'   => (bool) env('TELEGRAM_ENABLED', false),
        'bot_token' => env('TELEGRAM_BOT_TOKEN', ''),
        // Chat ID admin / grup, pisahkan dengan koma. Grup diawali "-". Contoh: 123456789,-1001234567890
        'chat_ids'  => env('TELEGRAM_CHAT_IDS', ''),
        // fallback = kirim hanya jika WA gagal / tidak aktif; always = selalu kirim bersama WA
        'mode'      => env('TELEGRAM_MODE', 'fallback'),
        'api_url'   => env('TELEGRAM_API_URL', 'https://api.telegram.org'),
        'timeout'   => (int) env('TELEGRAM_TIMEOUT', 10),
    ],

];
