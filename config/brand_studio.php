<?php

return [

    // Logo Studio: free, 100% local generation through the Ollama daemon
    // already used by the orchestrator. No cloud call is ever made.
    'enabled' => (bool) env('BRAND_STUDIO_ENABLED', true),
    'base_url' => env('BRAND_STUDIO_LLM_URL', 'http://127.0.0.1:11434'),
    'model' => env('BRAND_STUDIO_LLM_MODEL', 'qwen3.5:4b'),
    'timeout' => (int) env('BRAND_STUDIO_LLM_TIMEOUT', 600),

    'disk' => 'public',
    'logo_dir' => 'logos',

    'animation' => [
        'width' => (int) env('BRAND_STUDIO_ANIM_WIDTH', 512),
        'height' => (int) env('BRAND_STUDIO_ANIM_HEIGHT', 512),
        'fps' => (int) env('BRAND_STUDIO_ANIM_FPS', 30),
        'seconds' => (float) env('BRAND_STUDIO_ANIM_SECONDS', 4),
    ],

];
