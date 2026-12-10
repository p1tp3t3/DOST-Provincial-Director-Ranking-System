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

    // AI recommendations on the Performance Insights page (KpiRecommendationService).
    // Off until DOST clears sending KPI figures and the provinces' reasons to
    // an outside AI service: nothing is sent while AI_RECOMMENDATIONS_ENABLED
    // is false or the chosen provider's key is empty.
    'ai' => [
        'recommendations' => (bool) env('AI_RECOMMENDATIONS_ENABLED', false),
        'provider'        => env('AI_PROVIDER', 'gemini'),   // gemini · anthropic
    ],

    // Google's Gemini API. A key comes from Google AI Studio. On the free
    // tier Google may use what is sent to improve its products, and people
    // may read it; a key on a billed project is a paid service.
    'gemini' => [
        'key'   => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    ],

    // Anthropic's Claude API, the other choice for AI_PROVIDER.
    'anthropic' => [
        'key'   => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
    ],

];
