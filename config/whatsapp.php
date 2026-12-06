<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Cloud API Version
    |--------------------------------------------------------------------------
    |
    | The version of the WhatsApp Cloud API to use for all requests.
    |
    */

    'embedded_signup_enabled' => (bool) env('WHATSAPP_EMBEDDED_SIGNUP_ENABLED', false),

    'api_version' => env('WHATSAPP_API_VERSION', 'v27.0'),

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Graph API URL
    |--------------------------------------------------------------------------
    |
    | The base URL for the Meta Graph API.
    |
    */

    'api_url' => env('WHATSAPP_API_URL', 'https://graph.facebook.com'),

    /*
    |--------------------------------------------------------------------------
    | Meta App Credentials
    |--------------------------------------------------------------------------
    |
    | Credentials for your Meta App and Master System User Access Token.
    |
    */

    'app_id' => env('WHATSAPP_APP_ID'),

    'app_secret' => env('WHATSAPP_APP_SECRET'),

    'config_id' => env('WHATSAPP_CONFIG_ID'),

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Controls for message sending rate limits to comply with Meta's
    | WhatsApp Cloud API throughput limits.
    |
    */

    'template_sync_enabled' => (bool) env('WHATSAPP_TEMPLATE_SYNC_ENABLED', true),
    'template_sync_cron' => env('WHATSAPP_TEMPLATE_SYNC_CRON', '*/15 * * * *'),

    'rate_limit' => [
        'messages_per_second' => (int) env('WHATSAPP_RATE_LIMIT', 80),
        'batch_size' => (int) env('WHATSAPP_BATCH_SIZE', 50),
        'batch_delay_seconds' => (int) env('WHATSAPP_BATCH_DELAY', 2),
    ],

];
