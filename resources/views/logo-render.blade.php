<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Logo render scene</title>
    <style>
        html, body { margin: 0; padding: 0; background: #0b1220; }
        #stage { display: block; }
        #start {
            position: fixed; left: 20px; bottom: 20px; z-index: 10;
            padding: 12px 22px; border: 0; border-radius: 999px;
            background: #19c6b5; color: #06201d; font: 600 15px system-ui, sans-serif;
            cursor: pointer;
        }
        #render-status {
            position: fixed; left: 20px; bottom: 64px; z-index: 10;
            color: #9fb3c8; font: 12px system-ui, sans-serif;
        }
    </style>
</head>
<body>
<canvas id="stage" width="{{ $width }}" height="{{ $height }}"></canvas>
<button type="button" id="start">Start render</button>
<div id="render-status">waiting for logo&hellip;</div>

<script id="render-data" type="application/json">{!! $appJson !!}</script>
<script type="module" src="{{ asset('assets/logo-render.js') }}"></script>
</body>
</html>
