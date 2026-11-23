#!/usr/bin/env node
/**
 * Builds a job-specific HyperFrames composition (static HTML, deterministic
 * GSAP timeline) and renders it to MP4 with the local HyperFrames CLI.
 *
 * Usage:
 *   node render-hf.mjs --data job.json --out video.mp4 --work workdir
 *
 * The job JSON is produced by App\Services\HyperFramesRenderer. HyperFrames
 * renders the paused timeline frame by frame; nothing is screen-recorded.
 */
import { spawnSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync, copyFileSync, statSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const MARKS = /[\u0610-\u061A\u064B-\u065F\u0670\u06D6-\u06ED\u0640]/g;
const RENDERER_ROOT = resolve(HERE, '..');
const HF_BIN = process.env.HYPERFRAMES_BIN || join(RENDERER_ROOT, 'node_modules', 'hyperframes', 'bin', 'hyperframes.mjs');
const FFMPEG = process.env.HYPERFRAMES_FFMPEG_PATH || join(RENDERER_ROOT, 'node_modules', 'ffmpeg-static', 'ffmpeg.exe');
const FFPROBE = process.env.HYPERFRAMES_FFPROBE_PATH || join(RENDERER_ROOT, 'node_modules', 'ffprobe-static', 'bin', 'win32', 'x64', 'ffprobe.exe');

function arg(name, fallback = '') {
  const i = process.argv.indexOf('--' + name);
  return i >= 0 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

const dataPath = arg('data');
const outPath = resolve(arg('out'));
const workDir = resolve(arg('work'));
if (!dataPath || !existsSync(dataPath)) fail('missing --data JSON');
if (!existsSync(FFMPEG)) fail('ffmpeg not found at ' + FFMPEG);
if (!existsSync(FFPROBE)) fail('ffprobe not found at ' + FFPROBE);
if (!existsSync(HF_BIN)) fail('hyperframes CLI not found at ' + HF_BIN);

const data = JSON.parse(readFileSync(dataPath, 'utf8'));
const lang = String(data.language || 'fr').toLowerCase().startsWith('ar') ? 'ar' : 'fr';
const dims = { '16:9': [1920, 1080], '9:16': [1080, 1920], '1:1': [1080, 1080] }[data.format || '16:9'] || [1920, 1080];
const width = Number(data.width || dims[0]);
const height = Number(data.height || dims[1]);
const portrait = height > width;
const fps = Number(data.fps || 30);
const outro = Number(data.outro_seconds ?? 1.5);
const sections = (Array.isArray(data.sections) ? data.sections : []).map((s) => String(s || '').trim()).filter(Boolean);
const text = sections.join('\n\n') || String(data.text || '').trim();
const audioDuration = Number(data.duration) > 0 ? Number(data.duration) : probeDuration(resolve(data.audio));
if (!(audioDuration > 0)) fail('cannot determine audio duration');
const total = Math.max(4, audioDuration + outro);

const captions = buildCaptions(text, audioDuration, lang);
const brand = normalizeBrand(data.brand || {}, data.title || '');
const facts = data.facts || {};
const labels = Object.assign(defaultLabels(lang), data.labels || {});
const heroEnd = Math.min(3.2, Math.max(1.8, audioDuration * 0.08));
const factsIn = heroEnd + 0.35;
const factsEnd = Math.min(factsIn + 4.6, Math.max(factsIn + 2.6, audioDuration * 0.55));
const outroStart = Math.max(factsEnd + 2, total - Math.min(5.5, Math.max(3.4, outro + 2.6)));

const html = buildHtml({ data, lang, width, height, portrait, fps, total, audioDuration, outro, captions, brand, facts, labels, heroEnd, factsIn, factsEnd, outroStart });

rmSync(workDir, { recursive: true, force: true });
mkdirSync(join(workDir, 'assets', 'fonts'), { recursive: true });
mkdirSync(join(workDir, 'assets', 'vendor'), { recursive: true });
mkdirSync(join(workDir, 'assets', 'media'), { recursive: true });
cpSync(join(HERE, 'assets', 'fonts'), join(workDir, 'assets', 'fonts'), { recursive: true });
copyFileSync(join(HERE, 'assets', 'vendor', 'gsap.min.js'), join(workDir, 'assets', 'vendor', 'gsap.min.js'));
copyFileSync(resolve(data.audio), join(workDir, 'assets', 'narration.wav'));

let logoTag = '';
if (brand.logo && existsSync(brand.logo)) {
  const ext = brand.logo.toLowerCase().endsWith('.png') ? '.png' : '.svg';
  copyFileSync(brand.logo, join(workDir, 'assets', 'media', 'logo' + ext));
  logoTag = `<img class="logo" src="assets/media/logo${ext}" alt="" />`;
}

writeFileSync(join(workDir, 'index.html'), html.replace('__LOGO__', logoTag), 'utf8');
writeFileSync(join(workDir, 'meta.json'), JSON.stringify({ id: 'job-' + (data.job || 'x'), name: 'job-' + (data.job || 'x') }, null, 2));

mkdirSync(dirname(outPath), { recursive: true });

const env = {
  ...process.env,
  HYPERFRAMES_FFMPEG_PATH: FFMPEG,
  HYPERFRAMES_FFPROBE_PATH: FFPROBE,
  HYPERFRAMES_NO_UPDATE_CHECK: '1',
  HYPERFRAMES_NO_AUTO_INSTALL: '1',
};
if (process.env.HYPERFRAMES_BROWSER_PATH) env.HYPERFRAMES_BROWSER_PATH = process.env.HYPERFRAMES_BROWSER_PATH;

const args = [HF_BIN, 'render', workDir, '--output', outPath, '--fps', String(fps), '--crf', String(data.crf || 18), '--quiet', '--json'];
const res = spawnSync(process.execPath, args, { cwd: workDir, env, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, timeout: Number(data.timeout || 7200) * 1000 });

if (!existsSync(outPath) || statSync(outPath).size < 20000) {
  const tail = (res.stderr || '').slice(-1500) + (res.stdout || '').slice(-3000);
  fail('render failed (exit ' + res.status + '): ' + tail);
}

const size = statSync(outPath).size;
console.log('RESULT ' + JSON.stringify({ ok: true, out: outPath, bytes: size, duration: total, audio_duration: audioDuration, captions: captions.length, width, height, engine: 'hyperframes' }));

/* ------------------------------------------------------------------ */

function fail(msg) {
  console.error('HF_RENDER_ERROR ' + msg);
  process.exit(1);
}

function probeDuration(file) {
  const r = spawnSync(FFPROBE, ['-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', file], { encoding: 'utf8' });
  return parseFloat((r.stdout || '').trim());
}

function weight(t) {
  const plain = t.replace(MARKS, '');
  const letters = (plain.match(/[\p{L}\p{N}]/gu) || []).length;
  const punct = (plain.match(/[،,;؛:.!?؟]/g) || []).length;
  return Math.max(1, letters + punct * 6);
}

function buildCaptions(raw, duration, language) {
  const maxChars = language === 'ar' ? 66 : 96;
  const pieces = [];
  for (const section of raw.split(/\n+/)) {
    const sentences = section.match(/[^.!?؟]+[.!?؟]*/g) || [];
    for (const sentence of sentences) {
      let rest = sentence.trim();
      while (rest.length > maxChars) {
        let cut = -1;
        for (let i = Math.min(rest.length - 1, maxChars); i >= 32; i--) {
          if (/[،,;؛:]/.test(rest[i])) { cut = i + 1; break; }
        }
        if (cut < 0) {
          cut = rest.lastIndexOf(' ', maxChars);
          if (cut < 32) cut = maxChars;
          else cut = avoidOrphan(rest, cut);
        }
        pieces.push(rest.slice(0, cut).trim());
        rest = rest.slice(cut).trim();
      }
      if (rest) pieces.push(rest);
    }
  }
  if (!pieces.length) pieces.push(raw || '…');
  const w = pieces.map(weight);
  const sum = w.reduce((a, b) => a + b, 0) || 1;
  let t = 0;
  return pieces.map((piece, i) => {
    let dur = duration * (w[i] / sum);
    if (dur < 0.7 && i > 0) {
      // merge a too-short tail into the previous caption
      const prev = pieces[i - 1];
      pieces[i - 1] = prev + ' ' + piece;
      piece = '';
      dur = 0;
    }
    const start = t;
    t += dur;
    // French fragments often start after a comma: capitalize so a caption
    // never begins with a lowercase word when it is read alone.
    const shown = language === 'ar' ? piece : piece.charAt(0).toUpperCase() + piece.slice(1);
    return { text: shown, start, duration: dur };
  }).filter((c) => c.text && c.duration > 0);
}

/** Keep connector words attached to the noun they introduce, never split off alone. */
function avoidOrphan(text, cut) {
  const connectors = new Set([
    'à', 'de', 'du', 'des', 'la', 'le', 'les', 'un', 'une', 'et', 'ou', 'en',
    'sur', 'pour', 'avec', 'au', 'aux', 'dans', 'par', 'que', 'qui', 'vous',
  ]);
  const head = text.slice(0, cut).trimEnd();
  const lastWord = ((head.match(/[^\s]+$/) || [''])[0]).toLowerCase().replace(/[.,;:!?]+$/, '');
  const nextWord = ((text.slice(cut).trimStart().match(/^[^\s]+/) || [''])[0])
    .toLowerCase()
    .replace(/[.,;:!?]+$/, '');

  // Caption ends on a connector: add the introduced word to this caption.
  if (connectors.has(lastWord)) {
    const afterWord = text.indexOf(' ', cut + 1);

    return afterWord > 0 && afterWord - cut <= 20 ? afterWord : cut;
  }

  // Next caption would start on a connector: pull connector + word back.
  if (connectors.has(nextWord)) {
    const afterConnector = text.indexOf(' ', cut + 1);

    if (afterConnector < 0) return cut;

    const afterWord = text.indexOf(' ', afterConnector + 1);

    if (afterWord < 0) return cut;

    return afterWord - cut <= 30 ? afterWord : cut;
  }

  return cut;
}

function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}

function normalizeBrand(b, title) {
  const name = String(b.name || 'OPPORTUNITÉS MAROC').trim();
  const initials = String(b.initials || name.replace(/[^\p{L}\p{N} ]/gu, '').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => [...w][0]).join('')).toUpperCase() || 'OM';
  return {
    name,
    initials: initials.slice(0, 3),
    primary: b.primary || '#0A1128',
    secondary: b.secondary || '#00C2A8',
    accent: b.accent || '#FFB703',
    logo: b.logo || null,
    title: title || '',
  };
}

function defaultLabels(language) {
  return language === 'ar'
    ? { brand: 'فرص عمل بالمغرب', offer: 'العرض', position: 'المنصب', location: 'المدينة', contract: 'العقد', salary: 'الأجر', cta: 'قدّم الآن عبر رابط العرض', subscribe: 'اشترك', like: 'أعجبني', share: 'شارك' }
    : { brand: 'OPPORTUNITÉS MAROC', offer: "L'OFFRE", position: 'LE POSTE', location: 'VILLE', contract: 'CONTRAT', salary: 'SALAIRE', cta: "Postulez via le lien de l’offre", subscribe: 'Abonne-toi', like: 'Like', share: 'Partage' };
}

function buildHtml(p) {
  const { lang, width, height, portrait, total, audioDuration, captions, brand, facts, labels, heroEnd, factsIn, factsEnd, outroStart, data } = p;
  const rtl = lang === 'ar';
  const dir = rtl ? 'rtl' : 'ltr';
  const font = rtl ? "'Noto Naskh Arabic', 'Noto Sans', sans-serif" : "'Noto Sans', 'Noto Naskh Arabic', sans-serif";
  const size = (n) => Math.round(n * Math.min(width, height));
  const title = esc(data.title || brand.title || '');
  const factRows = [
    [labels.position, facts.position || data.title || ''],
    [labels.location, facts.location || ''],
    [labels.contract, facts.contract || ''],
    [labels.salary, facts.salary || ''],
  ].filter(([, v]) => String(v || '').trim() !== '');

  const captionHtml = captions.map((c) => {
    return `<div class="cap clip" data-start="${c.start.toFixed(3)}" data-duration="${c.duration.toFixed(3)}" data-track-index="4"><span>${esc(c.text)}</span></div>`;
  }).join('\n');

  const factsHtml = factRows.map(([k, v], i) => `
      <div class="fact" data-in="${(factsIn + i * 0.18).toFixed(2)}">
        <span class="fact-k">${esc(k)}</span>
        <span class="fact-v">${esc(v)}</span>
      </div>`).join('');

  return `<!doctype html>
<html lang="${lang}">
<head>
<meta charset="UTF-8" />
<title>${title}</title>
<style>
@font-face { font-family: 'Noto Sans'; src: url('assets/fonts/NotoSans.ttf') format('truetype'); font-weight: 100 900; }
@font-face { font-family: 'Noto Naskh Arabic'; src: url('assets/fonts/NotoNaskhArabic.ttf') format('truetype'); font-weight: 400 700; }
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; width: ${width}px; height: ${height}px; overflow: hidden; background: #060A18; }
body { font-family: ${font}; color: #F8FAFC; }
#root { position: relative; width: ${width}px; height: ${height}px; overflow: hidden; }
.scene { position: absolute; inset: 0; }
.scene-a { background: radial-gradient(120% 90% at 12% 0%, #14305E 0%, #0A1128 46%, #060A18 100%); }
.scene-b { background: radial-gradient(110% 80% at 86% 10%, #063B3B 0%, #0A1128 52%, #060A18 100%); }
.scene-c { background: radial-gradient(120% 100% at 50% 100%, #2A1650 0%, #0A1128 55%, #05070F 100%); }
.grid { position: absolute; inset: 0; opacity: .22;
  background-image: linear-gradient(rgba(255,255,255,.08) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.08) 1px, transparent 1px);
  background-size: ${size(0.055)}px ${size(0.055)}px; mask-image: radial-gradient(80% 70% at 50% 30%, #000 20%, transparent 75%); }
.blob { position: absolute; border-radius: 50%; filter: blur(${size(0.06)}px); opacity: .5; }
.blob-1 { width: ${size(0.46)}px; height: ${size(0.46)}px; left: ${size(0.55)}px; top: ${size(0.02)}px; background: radial-gradient(circle, ${brand.secondary}66 0%, transparent 68%); }
.blob-2 { width: ${size(0.38)}px; height: ${size(0.38)}px; left: ${size(0.02)}px; top: ${size(0.58)}px; background: radial-gradient(circle, ${brand.accent}55 0%, transparent 68%); }
.grain { position: absolute; inset: 0; opacity: .05; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='120'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='2'/%3E%3C/filter%3E%3Crect width='120' height='120' filter='url(%23n)' opacity='0.6'/%3E%3C/svg%3E"); }
.progress-track { position: absolute; left: 0; right: 0; top: 0; height: ${size(0.0045)}px; background: rgba(255,255,255,.12); z-index: 20; }
.progress { position: absolute; inset: 0; transform-origin: 0 50%; background: linear-gradient(90deg, ${brand.secondary}, ${brand.accent}); }
${rtl ? '.progress { transform-origin: 100% 50%; }' : ''}
.topbar { position: absolute; top: ${size(0.045)}px; left: ${size(0.05)}px; right: ${size(0.05)}px; display: flex; align-items: center; justify-content: space-between; z-index: 12; }
.brandline { display: flex; align-items: center; gap: ${size(0.012)}px; }
.monogram { width: ${size(0.052)}px; height: ${size(0.052)}px; border-radius: ${size(0.012)}px; display: flex; align-items: center; justify-content: center;
  background: linear-gradient(135deg, ${brand.secondary}, ${brand.accent}); color: #04121A; font-weight: 900; font-size: ${size(0.022)}px; letter-spacing: -.02em; }
.logo { height: ${size(0.05)}px; max-width: ${size(0.16)}px; object-fit: contain; border-radius: ${size(0.008)}px; }
.brandname { font-size: ${size(0.021)}px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: #E2E8F0; }
.chip { font-size: ${size(0.017)}px; font-weight: 800; letter-spacing: .18em; text-transform: uppercase; color: #04121A;
  background: ${brand.accent}; padding: ${size(0.008)}px ${size(0.016)}px; border-radius: 999px; }
.hero { position: absolute; left: ${size(0.06)}px; right: ${size(portrait ? 0.06 : 0.42)}px; top: ${size(portrait ? 0.16 : 0.19)}px; z-index: 10; }
.hero .kicker { font-size: ${size(0.019)}px; font-weight: 700; letter-spacing: .22em; text-transform: uppercase; color: ${brand.secondary}; margin-bottom: ${size(0.014)}px; }
.hero h1 { margin: 0; font-size: ${size(portrait ? 0.068 : 0.052)}px; line-height: 1.06; font-weight: 900; letter-spacing: -.02em;
  background: linear-gradient(100deg, #FFFFFF 10%, #D8E6FF 55%, ${brand.secondary} 100%); -webkit-background-clip: text; background-clip: text; color: transparent; }
.hero .company { margin-top: ${size(0.018)}px; font-size: ${size(0.024)}px; font-weight: 700; color: #CBD5E1; }
.hero .rule { width: ${size(0.13)}px; height: ${size(0.006)}px; margin-top: ${size(0.022)}px; background: linear-gradient(90deg, ${brand.accent}, transparent); border-radius: 999px; }
.facts { position: absolute; z-index: 11; display: flex; flex-direction: column; gap: ${size(0.014)}px;
  ${portrait
    ? `left: ${size(0.06)}px; right: ${size(0.06)}px; bottom: ${size(0.23)}px;`
    : `right: ${size(0.055)}px; top: ${size(0.23)}px; width: ${size(0.31)}px;`} }
.fact { background: rgba(10,17,40,.62); border: 1px solid rgba(255,255,255,.14); border-radius: ${size(0.014)}px;
  padding: ${size(0.016)}px ${size(0.018)}px; backdrop-filter: blur(8px); box-shadow: 0 ${size(0.008)}px ${size(0.03)}px rgba(0,0,0,.35); }
.fact-k { display: block; font-size: ${size(0.0135)}px; font-weight: 800; letter-spacing: .16em; text-transform: uppercase; color: ${brand.secondary}; margin-bottom: ${size(0.005)}px; }
.fact-v { display: block; font-size: ${size(0.023)}px; font-weight: 700; color: #F1F5F9; line-height: 1.25; }
.captions { position: absolute; left: 7%; right: 7%; bottom: ${size(0.075)}px; height: ${size(0.30)}px; z-index: 18; pointer-events: none; }
.cap { position: absolute; left: 0; right: 0; bottom: 0; opacity: 0; text-align: center; }
.cap span { display: inline-block; background: rgba(3,7,18,.78); border: 1px solid rgba(255,255,255,.12);
  padding: ${size(0.014)}px ${size(0.022)}px; border-radius: ${size(0.014)}px; color: #FFFFFF; font-weight: 700;
  font-size: ${size(portrait ? 0.034 : 0.029)}px; line-height: 1.42; max-width: 100%; text-wrap: balance; }
.cta { position: absolute; inset: 0; z-index: 16; display: flex; flex-direction: column; align-items: center; justify-content: center;
  gap: ${size(0.022)}px; background: radial-gradient(70% 60% at 50% 40%, rgba(0,194,168,.22), rgba(5,7,15,.94) 70%); opacity: 0; padding: ${size(0.08)}px; text-align: center; }
.cta .mono { width: ${size(0.11)}px; height: ${size(0.11)}px; border-radius: ${size(0.026)}px; display: flex; align-items: center; justify-content: center;
  background: linear-gradient(135deg, ${brand.secondary}, ${brand.accent}); color: #04121A; font-size: ${size(0.042)}px; font-weight: 900; }
.cta h2 { margin: 0; font-size: ${size(portrait ? 0.052 : 0.04)}px; font-weight: 900; line-height: 1.1; max-width: 86%; }
.cta .social { display: flex; gap: ${size(0.02)}px; flex-wrap: wrap; justify-content: center; }
.cta .social span { border: 1px solid rgba(255,255,255,.25); background: rgba(255,255,255,.06); padding: ${size(0.009)}px ${size(0.018)}px;
  border-radius: 999px; font-size: ${size(0.016)}px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
.foot { position: absolute; left: ${size(0.05)}px; bottom: ${size(0.022)}px; z-index: 15; font-size: ${size(0.014)}px; letter-spacing: .12em;
  text-transform: uppercase; color: rgba(226,232,240,.55); }
</style>
</head>
<body>
<div id="root" data-composition-id="main" data-width="${width}" data-height="${height}" data-start="0" data-duration="${total.toFixed(3)}" data-fps="${fps}">

  <div class="scene scene-a clip" data-start="0" data-duration="${heroEnd.toFixed(2)}"></div>
  <div class="scene scene-b clip" data-start="${heroEnd.toFixed(2)}" data-duration="${(factsEnd - heroEnd).toFixed(2)}"></div>
  <div class="scene scene-c clip" data-start="${factsEnd.toFixed(2)}" data-duration="${(outroStart - factsEnd).toFixed(2)}"></div>
  <div class="scene scene-a clip" data-start="${outroStart.toFixed(2)}" data-duration="${(total - outroStart).toFixed(2)}"></div>

  <div class="grid"></div>
  <div class="blob blob-1" id="blob1"></div>
  <div class="blob blob-2" id="blob2"></div>
  <div class="grain"></div>

  <div class="progress-track"><div class="progress" id="progress"></div></div>

  <div class="topbar clip" data-start="0" data-duration="${outroStart.toFixed(2)}">
    <div class="brandline">
      __LOGO__
      <div class="monogram">${esc(brand.initials)}</div>
      <div class="brandname">${esc(labels.brand || brand.name)}</div>
    </div>
    <div class="chip">${esc(labels.offer)}</div>
  </div>

  <div class="hero clip" id="hero" data-start="0" data-duration="${outroStart.toFixed(2)}">
    <div class="kicker">${esc(facts.company || brand.name)}</div>
    <h1>${title}</h1>
    <div class="company">${esc([facts.location, facts.contract].filter(Boolean).join(' · '))}</div>
    <div class="rule"></div>
  </div>

  <div class="facts clip" data-start="${factsIn.toFixed(2)}" data-duration="${Math.max(0.1, outroStart - factsIn).toFixed(2)}">
    ${factsHtml}
  </div>

  <div class="captions" data-track-kind="captions">
${captionHtml}
  </div>

  <div class="cta clip" data-start="${outroStart.toFixed(2)}" data-duration="${Math.max(0.1, total - outroStart).toFixed(2)}">
    <div class="mono">${esc(brand.initials)}</div>
    <h2>${esc(labels.cta)}</h2>
    <div class="social"><span>${esc(labels.subscribe)}</span><span>${esc(labels.like)}</span><span>${esc(labels.share)}</span></div>
  </div>

  <div class="foot clip" data-start="0" data-duration="${total.toFixed(2)}">${esc(labels.brand || brand.name)}</div>

  <audio id="narration" src="assets/narration.wav" data-start="0" data-duration="${audioDuration.toFixed(3)}"></audio>

  <script src="assets/vendor/gsap.min.js"></script>
  <script>
    window.__timelines = window.__timelines || {};
    const tl = gsap.timeline({ paused: true });
    const D = ${total.toFixed(3)};
    const heroEnd = ${heroEnd.toFixed(3)};
    const factsIn = ${factsIn.toFixed(3)};
    const outroStart = ${outroStart.toFixed(3)};

    document.querySelectorAll('[data-in]').forEach((el) => {
      tl.fromTo(el, { opacity: 0, y: 34 }, { opacity: 1, y: 0, duration: 0.6, ease: 'power3.out' }, parseFloat(el.dataset.in));
    });

    document.querySelectorAll('.cap').forEach((el) => {
      const s = parseFloat(el.dataset.start);
      const d = parseFloat(el.dataset.duration);
      tl.fromTo(el, { opacity: 0, y: 14 }, { opacity: 1, y: 0, duration: 0.16, ease: 'power2.out' }, s);
      tl.to(el, { opacity: 0, duration: 0.12, ease: 'power1.in' }, Math.max(s + 0.2, s + d - 0.14));
    });

    ${portrait ? '' : `tl.to('#hero', { scale: 0.66, x: -${size(0.015)}, y: -${size(0.06)}, transformOrigin: '0% 0%', duration: 0.7, ease: 'power3.inOut' }, heroEnd);`}
    tl.to('#hero', { opacity: 0, duration: 0.5, ease: 'power2.in' }, outroStart - 0.55);
    tl.to('.facts', { opacity: 0, duration: 0.5, ease: 'power2.in' }, outroStart - 0.55);
    tl.fromTo('.cta', { opacity: 0 }, { opacity: 1, duration: 0.55, ease: 'power2.out' }, outroStart);
    tl.fromTo('#progress', { scaleX: 0 }, { scaleX: 1, duration: D, ease: 'none' }, 0);
    tl.to('#blob1', { x: ${size(0.1)}, y: ${size(0.05)}, duration: D * 0.55, ease: 'sine.inOut' }, 0);
    tl.to('#blob1', { x: 0, y: 0, duration: D * 0.45, ease: 'sine.inOut' }, D * 0.55);
    tl.to('#blob2', { x: -${size(0.07)}, y: -${size(0.04)}, duration: D * 0.6, ease: 'sine.inOut' }, 0);
    tl.to('#blob2', { x: 0, y: 0, duration: D * 0.4, ease: 'sine.inOut' }, D * 0.6);

    window.__timelines['main'] = tl;
  </script>
</div>
</body>
</html>`;
}
