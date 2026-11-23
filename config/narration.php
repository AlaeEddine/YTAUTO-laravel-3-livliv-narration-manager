<?php

/*
|--------------------------------------------------------------------------
| Narration source (YOUR existing MySQL data - read-only)
|--------------------------------------------------------------------------
|
| The narration texts already live in your MySQL database. The app never
| creates or alters that table; it only reads it. Point the mapping at the
| real table/columns after running:
|
|     php artisan narration:inspect
|
| If the configured table does not exist, the NarrationRepository falls back
| to auto-detection: it scans every table, looks for a title-like column and
| a long-text column, and uses the best candidate (a banner in the UI shows
| what was detected). Pin the mapping in .env for stability.
|
*/

return [

    'table' => env('NARRATION_TABLE', 'narrations'),

    'columns' => [
        'id' => env('NARRATION_COLUMN_ID', 'id'),
        'title' => env('NARRATION_COLUMN_TITLE', 'title'),
        'content' => env('NARRATION_COLUMN_CONTENT', 'content'),
    ],

    // Optional ORDER BY column (defaults to the id column).
    'order_column' => env('NARRATION_ORDER_COLUMN'),

    'order_dir' => env('NARRATION_ORDER_DIR', 'asc'),

    'limit' => (int) env('NARRATION_LIMIT', 500),

    /*
    |----------------------------------------------------------------------
    | Write-back of the validation status onto YOUR narration table
    |----------------------------------------------------------------------
    |
    | "Both" persistence: a dedicated narration_validations table always
    | stores the full record; additionally, when write-back is enabled and
    | the columns below exist on your narration table, the Validate action
    | updates them on the narration row. The update is guarded by
    | Schema::hasColumn() so it is skipped (never fatal) when a column is
    | absent. `php artisan narration:inspect` prints a suggested ALTER
    | TABLE statement you may run to enable it.
    |
    */

    'writeback' => [
        'enabled' => (bool) env('NARRATION_WRITEBACK', true),
        'status_column' => env('NARRATION_STATUS_COLUMN', 'validation_status'),
        'audio_column' => env('NARRATION_AUDIO_COLUMN', 'audio_file'),
        'status_value' => env('NARRATION_STATUS_VALUE', 'validated'),
    ],

    /*
    |----------------------------------------------------------------------
    | Machine API (POST /api/jobs, GET /api/jobs/{id}, .../audio)
    |----------------------------------------------------------------------
    |
    | Optional shared secret. Empty = open (local development only).
    | The caller sends it as X-Api-Key (or a bearer token).
    |
    */

    'api' => [
        'key' => env('NARRATION_API_KEY', ''),
    ],

];
