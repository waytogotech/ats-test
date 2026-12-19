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
        'scheme' => 'https',
    ],
    'corphive' => [
    'base_url' => env('CORPHIVE_API_URL'),
    'auth_key' => env('CORPHIVE_ATS_AUTH_KEY'),
],
'edumarc' => [
    'api_key' => env('EDUMARC_SMS_API_KEY'),
],
'openai' => [
    'api_key' => env('OPENAI_API_KEY'),
    'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
    'base_url' => env(
        'OPENAI_BASE_URL',
        'https://api.openai.com/v1'
    ),
    'resume_parsing_enabled' => env(
        'OPENAI_RESUME_PARSING_ENABLED',
        false
    ),
    'resume_fallback' => env(
        'OPENAI_RESUME_FALLBACK',
        true
    ),
    'resume_timeout' => env(
        'OPENAI_RESUME_TIMEOUT',
        90
    ),
],
    

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],
       'google_calendar' => [
    'client_id' => env('GOOGLE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    'redirect_uri' => env(
        'GOOGLE_REDIRECT_URI',
        'https://ats.workassist.tech/api/google/calendar/callback'
    ),
    'calendar_id' => env('GOOGLE_CALENDAR_ID', 'primary'),

    'frontend_redirect_url' => env(
        'GOOGLE_CALENDAR_FRONTEND_REDIRECT_URL',
        'https://ats.workassist.tech/interviews'
    ),
],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

];
