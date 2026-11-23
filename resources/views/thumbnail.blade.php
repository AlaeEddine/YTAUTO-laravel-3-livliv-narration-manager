<!DOCTYPE html>
<html lang="{{ $data['language'] === 'ar' ? 'ar' : 'fr' }}" dir="{{ $data['language'] === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>Dream Job thumbnail</title>
    <style>
        @font-face { font-family: 'Archivo'; src: url('{{ asset('assets/fonts/archivo.ttf') }}') format('truetype'); font-weight: 100 900; font-display: block; }
        @font-face { font-family: 'Inter'; src: url('{{ asset('assets/fonts/inter.ttf') }}') format('truetype'); font-weight: 100 900; font-display: block; }

        :root {
            --bg1: {{ $data['palette']['bg1'] }};
            --bg2: {{ $data['palette']['bg2'] }};
            --primary: {{ $data['palette']['primary'] }};
            --accent: {{ $data['palette']['accent'] }};
            --text: {{ $data['palette']['text'] }};
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        html, body {
            width: {{ $data['width'] }}px;
            height: {{ $data['height'] }}px;
            overflow: hidden;
            background: var(--bg1);
            font-family: {{ $data['language'] === 'ar' ? "'Segoe UI', Tahoma, 'Arial', sans-serif" : "'Archivo', 'Inter', 'Segoe UI', sans-serif" }};
        }

        body { position: relative; }
        body.ar { font-family: 'Segoe UI', Tahoma, Arial, sans-serif; }

        .bg {
            position: absolute; inset: 0;
            background:
                radial-gradient(900px 620px at 78% 18%, color-mix(in srgb, var(--primary) 34%, transparent), transparent 70%),
                radial-gradient(760px 560px at 12% 94%, color-mix(in srgb, #FF9F1C 22%, transparent), transparent 72%),
                linear-gradient(135deg, var(--bg2) 0%, var(--bg1) 58%, #04070d 100%);
        }

        .grid {
            position: absolute; inset: 0; opacity: .14;
            background-image:
                linear-gradient(color-mix(in srgb, var(--text) 14%, transparent) 1px, transparent 1px),
                linear-gradient(90deg, color-mix(in srgb, var(--text) 14%, transparent) 1px, transparent 1px);
            background-size: 64px 64px;
            mask-image: radial-gradient(120% 100% at 50% 40%, #000 30%, transparent 82%);
        }

        .frame {
            position: absolute; inset: 20px;
            border: 2px solid color-mix(in srgb, #FFD426 26%, transparent);
            border-radius: 30px;
        }

        .sheen {
            position: absolute; top: 0; left: -20%; width: 140%; height: 220px;
            background: linear-gradient(180deg, color-mix(in srgb, var(--text) 8%, transparent), transparent);
            transform: rotate(-6deg);
        }

        /* Décor seulement : plus aucun texte que le titre. */
        header {
            position: absolute; top: 42px; left: 56px; right: 56px;
            z-index: 5;
        }

        body.ar header { left: auto; right: 56px; }

        .logo {
            width: 72px; height: 72px; object-fit: contain;
            filter: drop-shadow(0 10px 24px rgba(0,0,0,.55));
        }

        .avatar-wrap {
            position: absolute; inset: 0;
            display: flex; align-items: flex-end; justify-content: flex-end;
            padding-right: 28px;
            z-index: 2; pointer-events: none;
        }

        body.ar .avatar-wrap { justify-content: flex-start; padding-right: 0; padding-left: 28px; }

        .avatar-glow {
            position: absolute; width: 540px; height: 540px; bottom: 0; right: 6%;
            border-radius: 50%;
            background: radial-gradient(circle, color-mix(in srgb, #FF9F1C 32%, transparent), transparent 68%);
            filter: blur(18px);
        }

        body.ar .avatar-glow { right: auto; left: 6%; }

        .avatar {
            position: relative; height: 620px; max-width: 62%; object-fit: contain;
            opacity: .62;
            filter: drop-shadow(0 26px 50px rgba(0,0,0,.7));
        }

        main {
            position: absolute; top: 118px; bottom: 86px; left: 62px; right: 62px;
            display: flex; align-items: center; justify-content: center;
            z-index: 4;
        }

        .copy {
            position: relative;
            width: 100%; max-width: 1130px;
            display: flex; flex-direction: column; align-items: center; gap: 30px;
            text-align: center;
        }

        .copy::before {
            content: '';
            position: absolute; z-index: -1;
            width: 92%; height: 74%;
            top: 13%;
            background: radial-gradient(ellipse at center, rgba(0,0,0,.66) 0%, rgba(0,0,0,.28) 52%, transparent 78%);
            filter: blur(16px);
        }

        h1 {
            font-family: {{ $data['language'] === 'ar' ? "'Segoe UI', Tahoma, sans-serif" : "'Archivo', 'Segoe UI', sans-serif" }};
            font-size: {{ $data['titleFont'] ?? 96 }}px;
            line-height: 1.03; font-weight: 900; letter-spacing: -2px;
            max-width: 1130px;
            display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden;

            /* Jaune vif + liseré rouge : accrocheur, lisible, et sans
               background-clip:text (incompatible avec -webkit-line-clamp
               sous Chromium headless : le texte disparaissait). */
            color: #FFDD33;
            -webkit-text-stroke: 2px #C9271B;
            paint-order: stroke fill;
            text-shadow: 0 5px 0 #5A1405, 0 16px 32px rgba(0,0,0,.85);
        }

        body.ar h1 {
            font-size: {{ $data['titleFont'] ?? 84 }}px;
            letter-spacing: 0; line-height: 1.24; font-weight: 800;
        }

        .rule {
            width: 190px; height: 7px; border-radius: 999px;
            background: linear-gradient(90deg, #FFD426, #FF9A1F 52%, #F0442B);
            box-shadow: 0 8px 26px color-mix(in srgb, #FF9A1F 55%, transparent);
        }
    </style>
</head>
<body class="{{ $data['language'] === 'ar' ? 'ar' : 'fr' }}">
<div class="bg"></div>
<div class="grid"></div>
<div class="sheen"></div>
<div class="frame"></div>

<header>
    @if ($data['logo'])
        <img class="logo" src="{{ $data['logo'] }}" alt="">
    @endif
</header>

<div class="avatar-wrap">
    <div class="avatar-glow"></div>
    @if ($data['avatar'])
        <img class="avatar" id="avatar" src="{{ $data['avatar'] }}" alt="">
    @endif
</div>

<main>
    <section class="copy">
        <h1>{{ $data['title'] }}</h1>
        <div class="rule"></div>
    </section>
</main>

<script>
    (function () {
        const avatar = document.getElementById('avatar');
        const ready = () => {
            const fonts = document.fonts ? document.fonts.ready : Promise.resolve();
            fonts.then(() => setTimeout(() => { window.__thumbReady = true; }, 120));
        };

        if (avatar) {
            if (avatar.complete) ready();
            else {
                avatar.addEventListener('load', ready);
                avatar.addEventListener('error', ready);
            }
        } else {
            ready();
        }
    })();
</script>
</body>
</html>
