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

    /*
     * Claude API, for the Servio assistant. env() is read ONLY here: the rest of the app
     * uses config('services.anthropic.*'). (After `php artisan config:cache`, .env is no
     * longer loaded and env() outside config files returns null.)
     */
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        // Where requests go. Change it only to route through a gateway/proxy you trust:
        // it receives the API key and every message. Must be https (http only for localhost).
        'base_url' => env('ANTHROPIC_BASE_URL') ?: 'https://api.anthropic.com',
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 16000),
        // How many tool rounds Claude may do for ONE user message before Servio stops it:
        // a safety limit against loops (and surprise bills).
        'max_tool_rounds' => (int) env('ANTHROPIC_MAX_TOOL_ROUNDS', 10),
        'timeout' => (float) env('ANTHROPIC_TIMEOUT', 300),
        // The SDK retries rate limits / overloads / network errors itself, with backoff.
        'max_retries' => (int) env('ANTHROPIC_MAX_RETRIES', 2),
    ],

];
