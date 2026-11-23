<?php

/*
|--------------------------------------------------------------------------
| Livliv Player - existing assets, reused as-is
|--------------------------------------------------------------------------
|
| Path to your existing checkout of the Livliv player repository
| (github.com/livliv-dev/player). The app serves its files READ-ONLY over
| HTTP; nothing inside the checkout is modified, regenerated or redesigned.
| The avatar selector auto-scans {player_path}/characters/ for every
| character (folders containing model.json, or .livliv packages), so
| characters you add later appear automatically.
|
| The player ships as an npm package (@livliv-dev/player) and the checkout
| needs its dist/ build (dist/index.js, dist/voice.js) before the ESM
| modules can be imported in the browser. If dist/ is missing run once:
|
|     cd livliv-dev/player && npm ci && npm run build
|
| (or set LIVLIV_PLAYER_PATH to any directory that already contains a
| built dist/ - for example node_modules/@livliv-dev/player).
|
*/

return [

    'player_path' => env('LIVLIV_PLAYER_PATH', '../livliv-dev/player'),

    // Extra candidate locations probed when the path above does not exist.
    'fallback_paths' => [
        'livliv-dev/player',
        '../player',
        'player',
    ],

    // Sub-directories of the checkout scanned for characters. Older exports
    // were moved to chars(before)/: jobs that still reference them must keep
    // their own avatar instead of silently falling back to another face.
    'character_dirs' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('LIVLIV_CHARACTER_DIRS', 'characters,chars(before)'))
    ))),

    // Seconds to cache the scanned character list (0 = no cache).
    'scan_cache_seconds' => (int) env('LIVLIV_SCAN_CACHE_SECONDS', 60),

];
