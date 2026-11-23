<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Narration render scene</title>
    <script type="importmap">
    {
        "imports": {
            "@livliv-dev/player": "{{ $livlivUrls['index'] }}",
            "@livliv-dev/player/voice": "{{ $livlivUrls['voice'] }}"
        }
    }
    </script>
    <style>
        @font-face { font-family: 'Bebas Neue'; src: url('{{ asset('assets/fonts/bebas-neue.ttf') }}') format('truetype'); font-display: block; }
        @font-face { font-family: 'Playfair Display'; src: url('{{ asset('assets/fonts/playfair-display.ttf') }}') format('truetype'); font-display: block; font-weight: 400 900; }
        @font-face { font-family: 'Space Grotesk'; src: url('{{ asset('assets/fonts/space-grotesk.ttf') }}') format('truetype'); font-display: block; font-weight: 300 700; }
        @font-face { font-family: 'Inter'; src: url('{{ asset('assets/fonts/inter.ttf') }}') format('truetype'); font-display: block; font-weight: 100 900; }
        @font-face { font-family: 'JetBrains Mono'; src: url('{{ asset('assets/fonts/jetbrains-mono.ttf') }}') format('truetype'); font-display: block; font-weight: 100 800; }
        @font-face { font-family: 'Archivo'; src: url('{{ asset('assets/fonts/archivo.ttf') }}') format('truetype'); font-display: block; font-weight: 100 900; }
        html, body { margin: 0; padding: 0; background: #0b1220; }
        #stage { display: block; }
        #avatar { position: fixed; left: -4000px; top: 0; width: {{ $avatarWidth }}px; height: {{ $avatarHeight }}px; }
        #start {
            position: fixed; left: 24px; bottom: 24px; z-index: 10;
            padding: 14px 24px; border: 0; border-radius: 999px;
            background: #19c6b5; color: #06201d; font: 600 16px system-ui, sans-serif;
            cursor: pointer;
        }
        #render-status {
            position: fixed; left: 24px; bottom: 72px; z-index: 10;
            color: #9fb3c8; font: 13px system-ui, sans-serif;
        }
    </style>
</head>
<body>
<canvas id="stage" width="{{ $width }}" height="{{ $height }}"></canvas>
<canvas id="avatar" width="{{ $avatarWidth }}" height="{{ $avatarHeight }}"></canvas>
<button type="button" id="start">Start render</button>
<div id="render-status">waiting for avatar&hellip;</div>

<script id="render-data" type="application/json">{!! $appJson !!}</script>
<script type="module" src="{{ asset('assets/render.js') }}?v={{ is_file(public_path('assets/render.js')) ? filemtime(public_path('assets/render.js')) : 1 }}"></script>
</body>
</html>
