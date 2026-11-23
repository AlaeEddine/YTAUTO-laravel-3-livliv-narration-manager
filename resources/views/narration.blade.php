<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Livliv Narration Manager</title>
    <link rel="stylesheet" href="{{ asset('assets/style.css') }}?v={{ is_file(public_path('assets/style.css')) ? filemtime(public_path('assets/style.css')) : 1 }}">
    <script type="importmap">
    {
        "imports": {
            "@livliv-dev/player": "{{ $livlivUrls['index'] }}",
            "@livliv-dev/player/voice": "{{ $livlivUrls['voice'] }}"
        }
    }
    </script>
</head>
<body>
<header class="page-header">
    <div class="title-block">
        <h1>Livliv Narration Manager</h1>
        <p class="subtitle">MySQL narration texts &middot; TTS local (Realistic-Air / Habibi MAR) &middot; Livliv avatar player</p>
    </div>
    <div class="chips">
        <span class="chip" id="chip-tts" data-state="unknown" title="Local TTS engines (Realistic-Air FR, Habibi MAR AR)">TTS: checking&hellip;</span>
        <span class="chip" id="chip-livliv" data-state="{{ $livlivBuilt ? 'ok' : 'warn' }}"
              title="Existing player checkout @ {{ $livlivPath ?? 'not found' }}">
            Livliv: {{ $livlivBuilt ? 'ready' : 'dist/ missing' }}
        </span>
        <span class="chip" id="chip-db" data-state="{{ $dbError ? 'error' : 'ok' }}"
              title="Narration source table">
            MySQL: {{ $dbError ? 'unavailable' : ($mapping['table'] ?? 'no table') }}
        </span>
        <a class="chip" href="{{ url('/logo-studio') }}" style="text-decoration:none;color:inherit"
           title="Generateur local de logos et animations (Ollama)">
            Logo Studio
        </a>
    </div>
</header>

@if ($dbError)
    <div class="banner error">
        <strong>Database:</strong> {{ $dbError }}
    </div>
@elseif ($mapping && ($mapping['source'] ?? 'config') === 'auto')
    <div class="banner warn">
        <strong>Auto-detected narration table:</strong> <code>{{ $mapping['table'] }}</code>
        (title: <code>{{ $mapping['title'] }}</code>, text: <code>{{ $mapping['content'] }}</code>).
        Run <code>php artisan narration:inspect</code> and pin the mapping in <code>.env</code> for stability.
    </div>
@endif

@if (! $validationsOk)
    <div class="banner warn">
        The <code>narration_validations</code> table does not exist yet &mdash; run
        <code>php artisan migrate</code> once so validated narrations can be persisted.
    </div>
@endif

@if (! $livlivBuilt)
    <div class="banner warn">
        The Livliv player ESM build was not found (dist/index.js, dist/voice.js). Build it once:
        <code>cd {{ $livlivPath ?? '../livliv-dev/player' }} &amp;&amp; npm ci &amp;&amp; npm run build</code>,
        or set <code>LIVLIV_PLAYER_PATH</code> to a directory that already contains <code>dist/</code>.
    </div>
@endif

<main class="layout">

    {{-- ============================= Left: narration ============================= --}}
    <section class="panel">
        <h2>1. Narration text</h2>

        <label class="field-label" for="narration-select">
            Select a narration from MySQL ({{ count($narrationsFr) }} FR &middot; {{ count($narrationsAr) }} AR)
        </label>
        <select id="narration-select" class="wide">
            <option value="">&mdash; select a narration &mdash;</option>
            @if (count($narrationsFr) > 0)
                <optgroup label="FR &mdash; Français (Realistic-Air)">
                    @foreach ($narrationsFr as $narration)
                        <option value="{{ $narration['key'] }}">{{ $narration['title'] }}@if ($narration['validated']) &#10003; validated @endif</option>
                    @endforeach
                </optgroup>
            @endif
            @if (count($narrationsAr) > 0)
                <optgroup label="AR &mdash; العربية (Habibi MAR)">
                    @foreach ($narrationsAr as $narration)
                        <option value="{{ $narration['key'] }}">{{ $narration['title'] }}@if ($narration['validated']) &#10003; validated @endif</option>
                    @endforeach
                </optgroup>
            @endif
        </select>

        <div class="field-row">
            <div>
                <label class="field-label" for="voice-select">Voix TTS (Realistic-Air FR / Habibi AR)</label>
                <select id="voice-select" class="wide">
                    <option value="{{ $ttsVoiceFr }}">{{ $ttsVoiceFr }} (FR)</option>
                    <option value="{{ $ttsVoiceAr }}">{{ $ttsVoiceAr }} (AR)</option>
                </select>
            </div>
            <div class="char-count">
                <span id="char-count">0</span> characters
            </div>
        </div>

        <label class="field-label" for="narration-text">
            Narration text (editable &mdash; the preview that will be spoken)
        </label>
        <textarea id="narration-text" rows="12" placeholder="Select a narration above, then edit the text here if needed&hellip;"></textarea>

        <div class="buttons">
            <button type="button" id="btn-generate" class="btn primary">Generate audio</button>
            <button type="button" id="btn-validate" class="btn success" disabled>Validate</button>
            <button type="button" id="btn-reset" class="btn ghost">Clear status</button>
        </div>

        <div class="status-line" id="status-generation" data-state="info">No audio generated yet.</div>
        <div class="status-line" id="status-validation" data-state="info">Not validated.</div>

        <div class="audio-block">
            <label class="field-label">Audio preview</label>
            <audio id="audio-player" controls preload="auto"></audio>
            <div class="audio-meta" id="audio-meta"></div>
        </div>

        <div class="video-block">
            <label class="field-label" for="video-theme">Vidéo automatisée — thème et couleurs</label>
            <div class="field-row">
                <div>
                    <label class="field-label" for="video-theme">Thème</label>
                    <select id="video-theme" class="wide"></select>
                </div>
                <div>
                    <label class="field-label" for="video-palette">Couleurs</label>
                    <select id="video-palette" class="wide"></select>
                </div>
            </div>
            <div class="video-look">
                <span class="job-look__swatch" id="video-swatch" data-state="auto"></span>
                <span class="hint">Le rendu utilise ce thème et cette palette ; « auto » laisse le choix au plan Qwen / aléatoire par vidéo.</span>
            </div>
            <div class="buttons">
                <button type="button" id="btn-video" class="btn primary" disabled>Créer la vidéo (job)</button>
            </div>
            <div class="status-line" id="status-video" data-state="info">
                Génère puis valide la narration pour créer le job vidéo.
            </div>
        </div>
    </section>

    {{-- ============================= Right: avatar ============================= --}}
    <section class="panel">
        <h2>2. Livliv avatar</h2>

        <div class="canvas-wrap">
            <canvas id="avatar-canvas" width="512" height="768"></canvas>
        </div>
        <div class="status-line" id="status-player" data-state="info">Loading the Livliv player&hellip;</div>

        <div class="buttons">
            <button type="button" id="btn-play" class="btn primary" disabled>Play narration</button>
            <button type="button" id="btn-stop" class="btn ghost" disabled>Stop</button>
        </div>

        <label class="field-label">
            Select an avatar ({{ $charactersCount }} auto-scanned from the existing player assets)
        </label>
        <div class="avatar-grid" id="avatar-grid"></div>
    </section>

    {{-- ===================== Automated jobs (L2 -> MP4) ===================== --}}
    <section class="panel panel--wide">
        <h2>3. Automated videos (orchestrator &rarr; MP4)</h2>
        <div class="jobs-tabs" role="tablist" aria-label="Langue du flux vidéo">
            <button type="button" class="jobs-tab is-active" role="tab" id="tab-jobs-ar"
                    data-lang="ar" aria-controls="jobs-panel-ar" aria-selected="true">
                AR &mdash; العربية <code>{{ $ttsVoiceAr }}</code>
                <span class="jobs-tab__count" id="jobs-count-ar">0</span>
            </button>
            <button type="button" class="jobs-tab" role="tab" id="tab-jobs-fr"
                    data-lang="fr" aria-controls="jobs-panel-fr" aria-selected="false">
                FR &mdash; Français <code>{{ $ttsVoiceFr }}</code>
                <span class="jobs-tab__count" id="jobs-count-fr">0</span>
            </button>
        </div>
        <div class="jobs-tabpanels">
            <div class="jobs-column" role="tabpanel" id="jobs-panel-ar" aria-labelledby="tab-jobs-ar">
                <div class="status-line" id="status-jobs-ar" data-state="info">Loading AR jobs&hellip;</div>
                <div class="jobs-grid" id="jobs-list-ar"></div>
            </div>
            <div class="jobs-column" role="tabpanel" id="jobs-panel-fr" aria-labelledby="tab-jobs-fr" hidden>
                <div class="status-line" id="status-jobs-fr" data-state="info">Loading FR jobs&hellip;</div>
                <div class="jobs-grid" id="jobs-list-fr"></div>
            </div>
        </div>
    </section>

</main>

<footer class="page-footer">
    <span>TTS&nbsp;: Realistic-Air <code>{{ $ttsVoiceFr }}</code> (FR) &middot; Habibi MAR <code>{{ $ttsVoiceAr }}</code> (AR)</span>
    <span>CPU-only inference &middot; no other TTS engine is used</span>
</footer>

<script id="app-data" type="application/json">{!! $appJson !!}</script>
<script type="module" src="{{ asset('assets/app.js') }}?v={{ is_file(public_path('assets/app.js')) ? filemtime(public_path('assets/app.js')) : 1 }}"></script>
</body>
</html>
