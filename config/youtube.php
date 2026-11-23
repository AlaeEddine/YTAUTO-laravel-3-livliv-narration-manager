<?php

return [

    /*
    |--------------------------------------------------------------------------
    | YouTube publishing pack (consumed by the future L4 uploader)
    |--------------------------------------------------------------------------
    |
    | The hook is written by the local Qwen model when it is available; a
    | deterministic template is used otherwise. Offer details, donation CTA
    | and the offer link are always added by Laravel, never invented by the
    | model.
    |
    */

    'enabled' => (bool) env('YOUTUBE_PACK_ENABLED', true),

    'donation_url' => env('YOUTUBE_DONATION_URL', 'https://whydonate.com/fundraising/dream-job'),

    'channel_name' => env('YOUTUBE_CHANNEL_NAME', 'Dream Job'),

    'thumbnail' => [
        'width' => 1280,
        'height' => 720,
        'script' => env('YOUTUBE_THUMBNAIL_SCRIPT', base_path('video-renderer/thumbnail.mjs')),
        'timeout' => (int) env('YOUTUBE_THUMBNAIL_TIMEOUT', 120),
    ],

];
