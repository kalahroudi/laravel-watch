<?php

use Kalahroudi\Watch\Http\Middleware\Authorize;

return [

    'enabled' => env('WATCH_ENABLED', true),

    'path' => env('WATCH_PATH', 'watch'),

    'middleware' => [
        'web',
        Authorize::class,
    ],

    'storage' => [
        'connection' => env('WATCH_DB_CONNECTION'),
    ],

    'ingest' => [
        'driver' => env('WATCH_INGEST_DRIVER', 'direct'),
    ],

    'sampling' => [
        'requests' => env('WATCH_SAMPLE_REQUESTS', 1.0),
        'commands' => env('WATCH_SAMPLE_COMMANDS', 1.0),
        'jobs' => env('WATCH_SAMPLE_JOBS', 1.0),
    ],

    'thresholds' => [
        'request' => env('WATCH_THRESHOLD_REQUEST', 1000),
        'routes' => [
            // 'POST /checkout' => 2000,
        ],
        'job' => env('WATCH_THRESHOLD_JOB', 5000),
        'query' => env('WATCH_THRESHOLD_QUERY', 1000),
        'n_plus_one' => env('WATCH_THRESHOLD_N_PLUS_ONE', 10),
    ],

    'redact_keys' => [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'credentials',
        'credit_card',
        'card_number',
        'ssn',
    ],

    'log_level' => env('WATCH_LOG_LEVEL', 'info'),

    'max_entries_per_trace' => env('WATCH_MAX_ENTRIES_PER_TRACE', 500),

    'retention_days' => env('WATCH_RETENTION_DAYS', 14),

    'server' => env('WATCH_SERVER', gethostname() ?: 'unknown'),

    'deploy' => env('WATCH_DEPLOY'),

    'broadcast' => env('WATCH_BROADCAST', true),

    'poll_seconds' => env('WATCH_POLL_SECONDS', 15),

    'issue_prefix' => env('WATCH_ISSUE_PREFIX', 'WATCH'),

    'alerts' => [
        'notifiable' => env('WATCH_ALERT_EMAIL'),
        'routes' => [
            'slack' => env('WATCH_SLACK_WEBHOOK'),
        ],
        'throttle_minutes' => env('WATCH_ALERT_THROTTLE_MINUTES', 10),
    ],

    'ai' => [
        'enabled' => env('WATCH_AI_ENABLED', true),

        'provider' => env('WATCH_AI_PROVIDER'),

        'model' => env('WATCH_AI_MODEL'),

        'auto_triage' => env('WATCH_AI_AUTO_TRIAGE', false),

        // USD per 1M tokens, per model: ['gpt-5' => ['input' => 1.25, 'output' => 10.0]]
        'prices' => [
            //
        ],

        'daily_budget' => env('WATCH_AI_DAILY_BUDGET'),
    ],

    'schedule' => env('WATCH_SCHEDULE', true),

    'ignore_commands' => [
        // 'horizon',
    ],

    'ignore_paths' => [
        // 'horizon/api',
    ],

    'debug' => env('WATCH_DEBUG', false),

];
