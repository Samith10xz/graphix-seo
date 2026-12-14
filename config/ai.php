<?php

/*
|--------------------------------------------------------------------------
| AI layer
|--------------------------------------------------------------------------
| Each task type is routed to a provider. Change routing in .env without
| touching code. Add a provider: implement App\Contracts\AiProvider and
| register it under 'providers'.
*/

return [
    'tasks' => [
        // audit summaries, competitor insights, roadmap: quality first
        'analysis' => env('AI_TASK_ANALYSIS', 'claude'),
        // meta titles, content briefs, outreach emails
        'writing' => env('AI_TASK_WRITING', 'claude'),
        // intent labels, page summaries at volume: cost first
        'bulk' => env('AI_TASK_BULK', 'gemini'),
        // live Google searches (competitor discovery when DataForSEO is unavailable): Gemini only
        'search' => env('AI_TASK_SEARCH', 'gemini'),
    ],

    'providers' => [
        'claude' => [
            'class' => App\Modules\AI\Providers\ClaudeProvider::class,
            'api_key' => env('ANTHROPIC_API_KEY'),
            'model' => env('CLAUDE_MODEL', 'claude-sonnet-5-5'),
            'fast_model' => env('CLAUDE_FAST_MODEL', 'claude-haiku-5-5'),
            'base_url' => 'https://api.anthropic.com/v1',
            'version' => '2023-06-01',
        ],
        'gemini' => [
            'class' => App\Modules\AI\Providers\GeminiProvider::class,
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
            // model used with Google Search grounding (each search is billed by Google; see the pricing page)
            'search_model' => env('GEMINI_SEARCH_MODEL', env('GEMINI_MODEL', 'gemini-3.8-flash')),
            // used automatically when the configured model is not found (404), e.g. a retired model name in .env
            'fallback_model' => env('GEMINI_FALLBACK_MODEL', 'gemini-3.8-flash'),
            // second try for Google searches when the first model ran none (Search on the free tier works with this one)
            'search_fallback_model' => env('GEMINI_SEARCH_FALLBACK_MODEL', 'gemini-2.5-flash-lite'),
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        ],
    ],

    'timeout' => 120,
    'max_tokens' => 4096,
];
