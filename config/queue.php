<?php

// Only what differs from Laravel's defaults (the framework merges the rest in).
return [
    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            // Must be longer than the longest job timeout (300 s), or a second worker
            // starts a job that is still running.
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 330),
            'after_commit' => false,
        ],
        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 330),
            'block_for' => null,
            'after_commit' => false,
        ],
    ],
];
