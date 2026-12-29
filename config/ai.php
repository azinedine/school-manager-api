<?php

return [
    'enabled' => env('AI_ENABLED', true),

    // Supported: gemini | openai
    'provider' => env('AI_PROVIDER', 'gemini'),

    'daily_limit_per_teacher' => (int) env('AI_DAILY_LIMIT', 30),

    'max_tokens' => (int) env('AI_MAX_TOKENS', 2048),

    'temperature' => (float) env('AI_TEMPERATURE', 0.4),

    'timeout' => (int) env('AI_TIMEOUT', 45),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', env('AI_API_KEY')),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY', env('AI_API_KEY')),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
    ],
];
