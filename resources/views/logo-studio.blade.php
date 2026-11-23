<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Logo Studio &middot; local AI</title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #0b1220;
            --panel: #121c2d;
            --line: #223148;
            --ink: #e6eef7;
            --muted: #93a6bd;
            --accent: #19c6b5;
            --accent-ink: #06201d;
            --warn: #f0b429;
            --danger: #ff6b6b;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; background: radial-gradient(1200px 600px at 15% 0%, #14243a 0%, var(--bg) 55%);
            color: var(--ink); font: 15px/1.55 system-ui, -apple-system, Segoe UI, sans-serif;
        }
        header { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 22px 28px; border-bottom: 1px solid var(--line); }
        header h1 { margin: 0; font-size: 20px; letter-spacing: .02em; }
        header p { margin: 2px 0 0; color: var(--muted); font-size: 13px; }
        header a { color: var(--accent); text-decoration: none; font-size: 13px; }
        main { max-width: 1080px; margin: 0 auto; padding: 26px 20px 60px; display: grid; gap: 22px; }
        .card { background: var(--panel); border: 1px solid var(--line); border-radius: 16px; padding: 20px; }
        label { display: block; font-size: 13px; color: var(--muted); margin: 0 0 6px; }
        textarea, select {
            width: 100%; background: #0e1726; color: var(--ink); border: 1px solid var(--line);
            border-radius: 10px; padding: 11px 12px; font: inherit; outline: none;
        }
        textarea { min-height: 96px; resize: vertical; }
        textarea:focus, select:focus { border-color: var(--accent); }
        .row { display: grid; grid-template-columns: 1fr 220px; gap: 14px; }
        .actions { display: flex; align-items: center; gap: 14px; margin-top: 14px; flex-wrap: wrap; }
        button {
            border: 0; border-radius: 999px; padding: 11px 20px; font: 600 14px/1 system-ui, sans-serif;
            background: var(--accent); color: var(--accent-ink); cursor: pointer;
        }
        button.secondary { background: transparent; color: var(--ink); border: 1px solid var(--line); }
        button:disabled { opacity: .55; cursor: progress; }
        .hint { color: var(--muted); font-size: 12px; }
        .status { font-size: 13px; color: var(--muted); min-height: 18px; }
        .status.error { color: var(--danger); }
        .status.ok { color: var(--accent); }
        #result { display: none; }
        .result-grid { display: grid; grid-template-columns: 300px 1fr; gap: 22px; }
        .logo-preview {
            aspect-ratio: 1 / 1; border-radius: 18px; border: 1px solid var(--line);
            background: radial-gradient(circle at 50% 45%, #17263c 0%, #0b1220 70%);
            display: grid; place-items: center; padding: 26px;
        }
        .logo-preview svg { width: 100%; height: 100%; }
        .brand-name { margin: 0 0 4px; font-size: 24px; }
        .brand-tagline { margin: 0 0 16px; color: var(--muted); }
        .swatches { display: flex; gap: 8px; margin: 0 0 18px; }
        .swatch { width: 34px; height: 34px; border-radius: 9px; border: 1px solid rgba(255,255,255,.18); }
        .anim-row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        #anim-video { display: none; width: 100%; max-width: 420px; margin-top: 16px; border-radius: 14px; border: 1px solid var(--line); }
        .downloads { display: flex; gap: 14px; margin-bottom: 18px; }
        .downloads a { color: var(--accent); font-size: 13px; }
        @media (max-width: 760px) { .row, .result-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<header>
    <div>
        <h1>Logo Studio</h1>
        <p>100% local &middot; {{ $model }} &middot; SVG sécurisé &middot; animations MP4</p>
    </div>
    <a href="{{ url('/') }}">&larr; Narration Manager</a>
</header>

<main>
    <section class="card">
        <label for="brief">Décrivez votre marque ou votre projet</label>
        <div class="row">
            <textarea id="brief" placeholder="Ex. : chaîne YouTube sur les opportunités d'emploi au Maroc, sérieux et moderne"></textarea>
            <div>
                <label for="style">Style visuel</label>
                <select id="style">
                    @foreach ($styles as $style)
                        <option value="{{ $style }}">{{ ucfirst($style) }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="actions">
            <button id="generate" @disabled(! $enabled)>Générer le logo</button>
            <span class="hint">Le modèle local rédige le nom, la baseline, la palette et le SVG.</span>
        </div>
        <p class="status" id="status"></p>
    </section>

    <section class="card" id="result">
        <div class="result-grid">
            <div>
                <div class="logo-preview" id="logo-preview"></div>
            </div>
            <div>
                <h2 class="brand-name" id="brand-name"></h2>
                <p class="brand-tagline" id="brand-tagline"></p>
                <div class="swatches" id="swatches"></div>
                <div class="downloads">
                    <a id="download-svg" href="#" download>Telecharger le SVG</a>
                    <a id="open-svg" href="#" target="_blank" rel="noopener">Ouvrir le SVG</a>
                </div>
                <div class="anim-row">
                    <label for="animation" style="margin:0">Animation</label>
                    <select id="animation" style="width:180px">
                        @foreach ($animations as $animation)
                            <option value="{{ $animation }}">{{ ucfirst($animation) }}</option>
                        @endforeach
                    </select>
                    <button id="animate">Générer l'animation MP4</button>
                </div>
                <p class="hint" id="anim-status" style="margin-top:10px"></p>
                <video id="anim-video" controls loop playsinline></video>
            </div>
        </div>
    </section>
</main>

<script>
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const status = document.getElementById('status');
const result = document.getElementById('result');
const preview = document.getElementById('logo-preview');
const animStatus = document.getElementById('anim-status');
const animVideo = document.getElementById('anim-video');
const generateButton = document.getElementById('generate');
const animateButton = document.getElementById('animate');
let currentLogo = null;

function setStatus(node, message, kind) {
    node.textContent = message;
    node.className = 'status' + (kind ? ' ' + kind : '');
}

async function post(url, payload) {
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
        body: JSON.stringify(payload),
    });
    const data = await response.json().catch(() => ({}));

    if (!response.ok || !data.ok) {
        throw new Error(data.error || data.message || ('HTTP ' + response.status));
    }

    return data;
}

generateButton.addEventListener('click', async () => {
    const brief = document.getElementById('brief').value.trim();

    if (brief.length < 3) {
        setStatus(status, 'Décrivez votre projet en quelques mots.', 'error');
        return;
    }

    generateButton.disabled = true;
    setStatus(status, 'Génération locale en cours (peut prendre 1 à 3 minutes sur CPU)…');
    result.style.display = 'none';

    try {
        const data = await post('{{ url('/api/logo/generate') }}', {
            brief,
            style: document.getElementById('style').value,
        });

        currentLogo = data.logo;
        preview.innerHTML = data.logo.svg;
        document.getElementById('brand-name').textContent = data.logo.name || 'Sans nom';
        document.getElementById('brand-tagline').textContent = data.logo.tagline || '';
        document.getElementById('download-svg').href = data.logo.svg_url;
        document.getElementById('open-svg').href = data.logo.svg_url;

        const swatches = document.getElementById('swatches');
        swatches.innerHTML = '';
        (data.logo.palette || []).forEach((color) => {
            const swatch = document.createElement('span');
            swatch.className = 'swatch';
            swatch.style.background = color;
            swatch.title = color;
            swatches.appendChild(swatch);
        });

        animVideo.style.display = 'none';
        animStatus.textContent = '';
        result.style.display = 'block';
        setStatus(status, 'Logo généré et enregistré.', 'ok');
    } catch (error) {
        setStatus(status, 'Erreur : ' + error.message, 'error');
    } finally {
        generateButton.disabled = false;
    }
});

animateButton.addEventListener('click', async () => {
    if (!currentLogo) {
        return;
    }

    animateButton.disabled = true;
    animStatus.textContent = 'Rendu de l’animation en cours…';
    animVideo.style.display = 'none';

    try {
        const data = await post('{{ url('/api/logo/animate') }}', {
            folder: currentLogo.folder,
            animation: document.getElementById('animation').value,
        });

        animVideo.src = data.url + '?t=' + Date.now();
        animVideo.style.display = 'block';
        animVideo.play().catch(() => {});
        animStatus.textContent = 'Animation prête (' + Math.round(data.bytes / 1024) + ' Ko).';
    } catch (error) {
        animStatus.textContent = 'Erreur : ' + error.message;
    } finally {
        animateButton.disabled = false;
    }
});
</script>
</body>
</html>
