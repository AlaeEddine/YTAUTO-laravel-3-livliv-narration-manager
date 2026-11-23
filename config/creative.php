<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Creative direction (local Ollama / Qwen)
    |--------------------------------------------------------------------------
    |
    | Qwen reads the narration and returns a structured art direction plan:
    | palette, background pattern, icon, transition, energy and the keywords
    | that deserve an on-screen callout. It never receives commands, paths,
    | Playwright or any execution capability: Laravel validates the JSON and
    | owns every rendering decision.
    |
    */

    'enabled' => (bool) env('CREATIVE_ENABLED', true),

    'base_url' => env('OLLAMA_BASE_URL', 'http://127.0.0.1:11434'),

    'model' => env('CREATIVE_MODEL', 'qwen3.5:4b'),

    'timeout' => (int) env('CREATIVE_TIMEOUT', 240),

    'cache_dir' => env('CREATIVE_CACHE_DIR', storage_path('app/creative')),

];
