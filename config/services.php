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

    'google_calendar' => [
        'enabled' => env('GOOGLE_CALENDAR_ENABLED', false),
        'credentials_path' => env('GOOGLE_CALENDAR_CREDENTIALS_PATH', storage_path('app/google-calendar-service-account.json')),
        'default_calendar_id' => env('GOOGLE_CALENDAR_ID'),
        'marketing_calendar_id' => env('GOOGLE_MARKETING_CALENDAR_ID'),
        'team_calendars' => [
            'YES' => env('GOOGLE_CALENDAR_ID_YES'),
            'MOU' => env('GOOGLE_CALENDAR_ID_MOU'),
        ],
        'send_invites' => env('GOOGLE_CALENDAR_SEND_INVITES', false),
    ],
    'google_sheets' => [
        'credentials' => env('GOOGLE_SHEETS_CREDENTIALS', storage_path('app/google/service-account.json')),
        'product_master_id' => env('SHEET_PRODUCT_MASTER_ID', '1a382oFo39r2ck0kT5W3wVuHaC6DUvEBDVYcwT9rtsVQ'),
        'pricelist_id' => env('SHEET_PRICELIST_ID'),
        'demo_product_id' => env('SHEET_DEMO_PRODUCT_ID'),
        'demo_product_range' => env('SHEET_DEMO_PRODUCT_RANGE', 'Demo_Product_DB!A1:Z'),
        'customer_id' => env('SHEET_CUSTOMER_ID'),
    ],

];
