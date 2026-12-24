<?php

return [
    'engine' => [
        'url' => env('ENGINE_URL', 'http://engine:8000'),
        'key' => env('ENGINE_API_KEY'),
        'timeout' => 60,
        // where the engine sends crawl results (nginx on the Docker network)
        'callback_url' => env('ENGINE_CALLBACK_URL', 'http://nginx'),
    ],

    'dataforseo' => [
        'login' => env('DATAFORSEO_LOGIN'),
        'password' => env('DATAFORSEO_PASSWORD'),
        'base_url' => 'https://api.dataforseo.com/v3',
        // cache results this many days so repeat lookups cost nothing
        'cache_days' => 7,
        // model asked for the AI Search Visibility step
        'chatgpt_model' => env('DATAFORSEO_CHATGPT_MODEL', 'gpt-4.1-mini'),
    ],

    // Google sign-in for Search Console (OAuth client from Google Cloud Console → APIs & Services → Credentials).
    // Authorised redirect URI: https://<your app address>/google/callback
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'pagespeed' => [
        'key' => env('PAGESPEED_API_KEY'),
    ],

    // MCP connector (Claude). Leave MCP_BASE_URL empty to use the address the request came in on.
    'mcp' => [
        'base_url' => env('MCP_BASE_URL'),
    ],
];
