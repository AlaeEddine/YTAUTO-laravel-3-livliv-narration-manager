<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | API narrations are processed asynchronously (local TTS synthesis can
    | take several minutes). The MySQL database also holds the collector's
    | and orchestrator's queue tables, so L3 uses its own table names: a
    | worker can only ever consume this application's jobs.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'l3_jobs'),
            'queue' => env('DB_QUEUE_QUEUE', 'default'),
            // Doit dépasser GenerateNarrationJob::$timeout (43200 s), sinon
            // le job est réservé une seconde fois pendant que le moteur TTS
            // synthétise encore (deux WAV concurrents et coûteux).
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 45000),
            'after_commit' => false,
        ],

    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => env('DB_QUEUE_BATCHES_TABLE', 'l3_job_batches'),
    ],

    'failed' => [
        'driver' => env('FAILED_QUEUE_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => env('DB_QUEUE_FAILED_TABLE', 'l3_failed_jobs'),
    ],

];
