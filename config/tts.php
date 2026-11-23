<?php

return [

    /*
    |--------------------------------------------------------------------------
    | TTS engine selection
    |--------------------------------------------------------------------------
    |
    | The engine id travels in the narration payload (meta.tts). An explicit
    | id always wins (tests, legacy jobs). When the payload leaves it empty
    | or sends "auto", language_defaults picks the engine for the narration
    | language:
    |
    |   français -> realisticair : Realistic-Air 0.6B, runtime local,
    |               reference voice "francais1"
    |   darija   -> habibi       : Habibi-TTS MAR, reference voice "arab1_ref"
    |
    | Ce sont les deux seuls moteurs de production.
    |
    */

    'default' => env('TTS_ENGINE', 'auto'),

    // Apache runs as a service without USERPROFILE/HOME: the Python engines
    // crash on Path.home() and lose the HF cache. Both children get this
    // profile explicitly.
    'home' => env('TTS_HOME', 'C:\\Users\\Admin'),

    'language_defaults' => [
        'fr' => env('TTS_ENGINE_FR', 'realisticair'),
        'ar' => env('TTS_ENGINE_AR', 'habibi'),
    ],

    'engines' => [
        'realisticair' => App\Services\RealisticAirClient::class,
        'habibi' => App\Services\HabibiClient::class,
    ],

    'realisticair' => [
        'python' => env('REALISTICAIR_PYTHON', 'C:\\AI-TTS\\realistic-air\\realistic-air-env\\Scripts\\python.exe'),
        'script' => env('REALISTICAIR_SCRIPT', base_path('scripts/tts/realistic_air_infer.py')),
        'model_dir' => env('REALISTICAIR_MODEL_DIR', 'C:\\AI-TTS\\realistic-air\\realistic-air-model'),
        'voices_dir' => env('REALISTICAIR_VOICES_DIR', 'C:\\Users\\Admin\\Downloads\\YTautomation\\voices'),
        // Production French voice: francais1 (per project decision).
        'voice_fr' => env('REALISTICAIR_VOICE_FR', 'francais1'),
        // Accepted reference voices (francais1 is the default; francais2
        // stays selectable for manual studio runs).
        'allowed_voices' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'REALISTICAIR_ALLOWED_VOICES',
            'francais1,francais2'
        ))))),
        'threads' => (int) env('REALISTICAIR_THREADS', 4),
        'temperature' => (float) env('REALISTICAIR_TEMPERATURE', 0.7),
        'top_p' => (float) env('REALISTICAIR_TOP_P', 0.95),
        // The model collapses on long input: narration is cut into sentence
        // groups of this size, generated one by one, then joined.
        'chunk_chars' => (int) env('REALISTICAIR_CHUNK_CHARS', 190),
        // 21,5 frames/s de codec : 512 tokens = 23,8 s max par chunk de
        // 190 caractères. 4096 (190 s) faisait générer le modèle sans fin.
        'max_new_tokens' => (int) env('REALISTICAIR_MAX_NEW_TOKENS', 512),
        // Rendu commercial : tempo 1.12 retenu en production.
        'tempo' => (float) env('REALISTICAIR_TEMPO', 1.12),
        'ffmpeg' => env('REALISTICAIR_FFMPEG', base_path('video-renderer/node_modules/ffmpeg-static/ffmpeg.exe')),
        // Une narration FR complète a déjà pris 4h24 sur CPU (sans GPU) :
        // 4h de timeout tuaient la synthèse juste avant la fin. 6h laisse
        // une marge sans changer la qualité ni les paramètres du modèle.
        'timeout' => (int) env('REALISTICAIR_TIMEOUT', 21600),
    ],

    'habibi' => [
        'cli' => env('HABIBI_CLI', 'C:\\AI-TTS\\habibi-env\\Scripts\\habibi-tts_infer-cli.exe'),
        'cwd' => env('HABIBI_CWD', 'C:\\AI-TTS'),
        'model' => env('HABIBI_MODEL', 'Specialized'),
        'dialect' => env('HABIBI_DIALECT', 'MAR'),
        // Reference voices live in the shared voices/ folder. Production uses
        // arab1_ref: the first two sentences of arab1 (~9.6 s), with a
        // transcript that matches the cut audio exactly. The original 21 s
        // arab1 sample ended on "خذ وقتك، فأنا بجانبك دائما." and F5-TTS kept
        // leaking that tail into the narration; the short reference removes
        // the phrase from the model's context entirely and also restores a
        // sane CLI chunk size (its max_chars formula needs ref < 22 s).
        // arab1/arab2 stay selectable for manual studio runs.
        'voices_dir' => env('HABIBI_VOICES_DIR', env('REALISTICAIR_VOICES_DIR', 'C:\\Users\\Admin\\Downloads\\YTautomation\\voices')),
        'voice_ar' => env('HABIBI_VOICE_AR', 'arab1_ref'),
        'allowed_voices' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'HABIBI_ALLOWED_VOICES',
            'arab1_ref,arab1,arab2'
        ))))),
        // Legacy fallbacks, used only when the arab1 reference files are
        // missing from voices_dir (kept so an older install keeps working).
        'ref_audio' => env('HABIBI_REF_AUDIO', 'C:\\AI-TTS\\male_mar.wav'),
        'ref_text' => env('HABIBI_REF_TEXT', 'باراكا من الهضرة'),
        'device' => env('HABIBI_DEVICE', 'cpu'),
        // 0 = leave Habibi's own duration estimator on. fix_duration is the
        // TOTAL (reference + generated) duration of every batch, so the old
        // value 23.0 with a 21 s reference forced each batch to ~1.9 s of
        // speech regardless of its text: the model truncated sentences and
        // filled the gap with reference words. The estimator scales the
        // generated length with the batch text, which is what we want.
        'batch_fix_duration' => (float) env('HABIBI_FIX_DURATION', 0),
        'threads' => (int) env('HABIBI_THREADS', 4),
        'timeout' => (int) env('HABIBI_TIMEOUT', 43200),
    ],

];
