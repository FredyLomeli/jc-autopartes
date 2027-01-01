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

    'whatsapp' => [
        'driver' => env('WHATSAPP_DRIVER', 'simulated'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
    ],

    'webpush' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:contacto@jc-autopartes-tepa.com'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    'paquetexpress' => [
        'env' => env('PAQUETEXPRESS_ENV', 'qa'),
        'base_url_qa' => env('PAQUETEXPRESS_BASE_URL_QA', 'https://qaglp.paquetexpress.com.mx'),
        'base_url_prod' => env('PAQUETEXPRESS_BASE_URL_PROD', 'https://cc.paquetexpress.com.mx'),
        'timeout' => (int) env('PAQUETEXPRESS_TIMEOUT', 12),
        'cache_ttl' => (int) env('PAQUETEXPRESS_CACHE_TTL', 300),
        'default_shp_code' => (string) env('PAQUETEXPRESS_DEFAULT_SHP_CODE', '2'),
        'heavy_shp_code' => (string) env('PAQUETEXPRESS_HEAVY_SHP_CODE', '2'),
        'quoter' => [
            'user' => env('PAQUETEXPRESS_QUOTER_USER', env('PAQUETEXPRESS_USER', '')),
            'password' => env('PAQUETEXPRESS_QUOTER_PASSWORD', ''),
            'type' => (int) env('PAQUETEXPRESS_QUOTER_TYPE', 1),
            'token' => env('PAQUETEXPRESS_QUOTER_TOKEN', ''),
        ],
        'rad' => [
            'user' => env('PAQUETEXPRESS_RAD_USER', env('PAQUETEXPRESS_USER', '')),
            'password_base64' => env('PAQUETEXPRESS_RAD_PASSWORD_BASE64')
                ?: (env('PAQUETEXPRESS_RAD_PASSWORD') ? base64_encode((string) env('PAQUETEXPRESS_RAD_PASSWORD')) : ''),
            'client_id' => env('PAQUETEXPRESS_CLIENT_ID', ''),
        ],
        'tracking' => [
            'token' => env('PAQUETEXPRESS_TRACKING_TOKEN', ''),
            'cache_ttl' => (int) env('PAQUETEXPRESS_TRACKING_CACHE_TTL', 300),
        ],
    ],

];
