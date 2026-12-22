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

    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        // Firebase project number: every OAuth client id of our apps starts with it.
        'project_number' => env('GOOGLE_PROJECT_NUMBER') ?: '302191973529',
    ],

    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID'),
    ],

    'google_vision' => [
        'key' => env('GOOGLE_VISION_API_KEY'),
    ],

    'agora' => [
        'app_id'      => env('AGORA_APP_ID'),
        'certificate' => env('AGORA_APP_CERTIFICATE'),
        'ttl'         => (int) env('AGORA_TOKEN_TTL', 3600),
    ],

    'plasgate' => [
        'private_key' => env('PLASGATE_PRIVATE_KEY'),
        'secret'      => env('PLASGATE_SECRET'),
        'sender'      => env('PLASGATE_SENDER', 'PlasGateUAT'),
        'url'         => env('PLASGATE_URL', 'https://cloudapi.plasgate.com/rest/send'),
    ],

];
