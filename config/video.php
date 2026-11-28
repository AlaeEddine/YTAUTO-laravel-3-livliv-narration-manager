<?php

return [

    /*
    |--------------------------------------------------------------------------
    | MP4 rendering (headless Chromium + ffmpeg)
    |--------------------------------------------------------------------------
    |
    | The narration job synthesizes the WAV first, then a headless Chromium
    | page renders the Livliv avatar scene and pushes one JPEG per timeline
    | frame to the renderer, which encodes H.264 and muxes the narration
    | with ffmpeg.
    |
    */

    'enabled' => (bool) env('VIDEO_RENDER_ENABLED', true),

    // livliv     : existing avatar scene captured frame by frame
    // hyperframes: HTML/GSAP composition rendered by the local HyperFrames CLI
    'engine' => env('VIDEO_ENGINE', 'livliv'),

    // Default aspect ratio for HyperFrames renders: 16:9, 9:16 or 1:1.
    'format' => env('VIDEO_FORMAT', '16:9'),

    // Node.js executable used to launch the renderer.
    'node_binary' => env('VIDEO_NODE_BINARY', 'node'),

    // Directory holding render.mjs + node_modules (puppeteer, ffmpeg-static).
    'renderer_path' => env('VIDEO_RENDERER_PATH', base_path('video-renderer')),

    'hyperframes' => [
        'script' => env('VIDEO_HF_SCRIPT', base_path('video-renderer/hyperframes/render-hf.mjs')),
        'ffmpeg' => env('VIDEO_HF_FFMPEG', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe')),
        'ffprobe' => env('VIDEO_HF_FFPROBE', base_path('video-renderer/node_modules/ffprobe-static/bin/win32/x64/ffprobe.exe')),
        // Empty = let HyperFrames use its managed browser.
        'browser' => env('VIDEO_HF_BROWSER', ''),
        'work_dir' => env('VIDEO_HF_WORK_DIR', storage_path('app/hf-work')),
        'crf' => (int) env('VIDEO_HF_CRF', 18),
    ],

    // Output size of the rendered video.
    'width' => (int) env('VIDEO_WIDTH', 1920),
    'height' => (int) env('VIDEO_HEIGHT', 1080),
    'fps' => (int) env('VIDEO_FPS', 60),

    // H.264 quality: CRF 16 + preset "medium" keep the 1080p60 gradients
    // clean (the former CRF 18 / veryfast was the visible quality drop on
    // dark backgrounds). Encode cost stays well below the capture rate.
    'crf' => (int) env('VIDEO_CRF', 16),
    'preset' => env('VIDEO_PRESET', 'medium'),
    'audio_bitrate' => env('VIDEO_AUDIO_BITRATE', '192k'),

    // Hard cap: a 190 s narration at 1080p60 takes ~2450 s on the 4-core
    // box, so 2400 s cut the last frames of job #3. Leave real headroom.
    'timeout_seconds' => (int) env('VIDEO_TIMEOUT', 7200),

    // Blocking QA duplicate check. The livliv avatar layout is intentionally
    // similar across jobs; keep the guard opt-in/tunable so it does not block
    // every valid render as a false duplicate.
    'qa_duplicate_enabled' => (bool) env('VIDEO_QA_DUPLICATE_ENABLED', false),
    'qa_duplicate_threshold' => (float) env('VIDEO_QA_DUPLICATE_THRESHOLD', 0.995),

    // Extra seconds of avatar-only scene after the narration ends.
    'outro_seconds' => (float) env('VIDEO_OUTRO_SECONDS', 1.5),
];
