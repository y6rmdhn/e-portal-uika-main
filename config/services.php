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
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],
    'simpeg' => [
        'url'     => env('SIMPEG_API_URL', 'http://localhost:3000'),
        'api_key' => env('SIMPEG_API_KEY'),
    ],
    'siakad' => [
        'url' => env('SIAKAD_API_URL', 'http://localhost:3000'),
    ],
    // Secret back-channel logout E-Portal -> aplikasi lain. WAJIB di-set di .env
    // (tanpa nilai default). Sama dengan EXTERNAL_SYNC_API_KEY? JANGAN: pakai
    // kunci terpisah dari kunci sinkronisasi.
    'sso' => [
        'logout_secret' => env('SSO_LOGOUT_SECRET'),
        'provision_key' => env('SSO_PROVISION_KEY'),
    ],
];
