/**
 * Livliv render stage for L3.
 *
 * The page is opened by video-renderer/render.mjs in headless Chromium.
 * Rendering is frame-stepped, not clocked: for each timeline index the page
 * advances the scene exactly 1/fps, draws the Livliv avatar from a
 * deterministic pose (renderPose), composites the art direction, and pushes
 * one JPEG to the host, which pipes it into ffmpeg with the narration WAV.
 * A slow machine therefore renders slower, never out of sync.
 *
 * The talking avatar is never replaced: it keeps the Livliv rig, expressions,
 * lip sync from the real RMS envelope and a scripted performance (greeting
 * smile, reading glances, blinks, nods on keywords, closing CTA).
 */
import { Player } from '@livliv-dev/player';
import { createScene3d } from './scene3d.js';
import {
    extractEnvelope,
    levelAt as envelopeLevelAt,
    brightAt as envelopeBrightAt,
    speechLevel as envelopeSpeechLevel,
    createLipSync,
} from './lipsync.js';

const data = JSON.parse(document.getElementById('render-data').textContent);
const stage = document.getElementById('stage');
const ctx = stage.getContext('2d');
const avatarCanvas = document.getElementById('avatar');
const statusEl = document.getElementById('render-status');
const startBtn = document.getElementById('start');

const W = stage.width;
const H = stage.height;
const U = H / 1080;
const px = (value) => Math.round(value * U);
const FPS = Math.max(1, Number(data.fps) || 30);
const RTL = data.language === 'ar';
const OUTRO = Math.max(0, Number(data.outro_seconds) || 0);
const DONATION = data.donation && typeof data.donation === 'object' ? data.donation : null;
const AVW = avatarCanvas.width;
const AVH = avatarCanvas.height;
// Share of the player canvas hidden at the bottom: it carries the LivLiv mark
// and its corner icon. 7.5 % of 1350 px = ~100 px, tuned on the exported model.
const AVATAR_CUT_RATIO = 0.075;

// ------------------------------------------------------------- art direction
const plan = data.plan && typeof data.plan === 'object' ? data.plan : {};

/**
 * Creative families. Each one is a complete look, not a colour swap: its own
 * display face, text face, tracking, weight and motion character. Qwen picks
 * the key; the rest of the engine reads only this table, so a new family can
 * be added without touching the composition code.
 */
const ART_DIRECTIONS = {
    cinematic_luxury: { display: '"Playfair Display"', text: '"Inter"', tracking: 1, weight: 700, titleCase: 'none', pace: 0.85, impact: 1.15, caps: false },
    premium_product: { display: '"Archivo"', text: '"Inter"', tracking: 1.5, weight: 800, titleCase: 'none', pace: 1, impact: 1.1, caps: false },
    futuristic_technology: { display: '"Space Grotesk"', text: '"Inter"', tracking: 3, weight: 700, titleCase: 'upper', pace: 1.15, impact: 1, caps: true },
    editorial: { display: '"Playfair Display"', text: '"Inter"', tracking: 0.5, weight: 600, titleCase: 'none', pace: 0.95, impact: 1, caps: false },
    corporate: { display: '"Archivo"', text: '"Inter"', tracking: 2, weight: 700, titleCase: 'upper', pace: 1, impact: 0.9, caps: true },
    dynamic_commercial: { display: '"Bebas Neue"', text: '"Inter"', tracking: 2.5, weight: 400, titleCase: 'upper', pace: 1.25, impact: 1.2, caps: true },
    industrial: { display: '"Archivo"', text: '"JetBrains Mono"', tracking: 2, weight: 700, titleCase: 'upper', pace: 1.05, impact: 1.05, caps: true },
    architectural_minimal: { display: '"Inter"', text: '"Inter"', tracking: 4, weight: 300, titleCase: 'upper', pace: 0.9, impact: 0.85, caps: true },
    financial_motion: { display: '"JetBrains Mono"', text: '"Inter"', tracking: 2, weight: 700, titleCase: 'upper', pace: 1.1, impact: 1, caps: true },
    fashion_beauty: { display: '"Playfair Display"', text: '"Inter"', tracking: 5, weight: 500, titleCase: 'upper', pace: 0.8, impact: 1.1, caps: true },
};

const ART_KEYS = Object.keys(ART_DIRECTIONS);

const ENERGY_PRE = Math.min(1, Math.max(0.3, Number(plan.energy) || 0.7));
const MOOD_PRE = ['energetic', 'calm', 'premium', 'urgent'].includes(plan.mood) ? plan.mood : 'energetic';

// Deterministic fallback when the planner has no opinion, so the families are
// still spread across jobs instead of collapsing onto a single default.
const ART_KEY = ART_KEYS.includes(plan.art_direction)
    ? plan.art_direction
    : (MOOD_PRE === 'premium' ? 'cinematic_luxury'
        : MOOD_PRE === 'calm' ? 'architectural_minimal'
            : (ENERGY_PRE > 0.9 ? 'dynamic_commercial' : 'premium_product'));

const ART = ART_DIRECTIONS[ART_KEY];
window.__art = ART_KEY;
const DISPLAY = `${ART.display}, "Segoe UI", "Tahoma", sans-serif`;
const FONT = `${ART.text}, "Segoe UI", "Tahoma", sans-serif`;

function hex(value, fallback) {
    return /^#[0-9a-f]{6}$/i.test(String(value || '')) ? String(value).toUpperCase() : fallback;
}

// Uppercase display text with the family's tracking, matching the art direction.
function artText(value) {
    const text = String(value ?? '');
    return ART.caps ? text.toUpperCase() : text;
}

const PAL = {
    bg1: hex(plan.palette && plan.palette.bg1, '#070D1A'),
    bg2: hex(plan.palette && plan.palette.bg2, '#0E2233'),
    primary: hex(plan.palette && plan.palette.primary, '#19C6B5'),
    accent: hex(plan.palette && plan.palette.accent, '#F0B429'),
    text: hex(plan.palette && plan.palette.text, '#EAF2FB'),
};

const PATTERNS = ['grid', 'dots', 'diagonal', 'waves', 'none'];
const TRANSITIONS = ['wipe', 'slide', 'fade'];
const PATTERN = PATTERNS.includes(plan.pattern) ? plan.pattern : 'grid';
const TRANSITION = TRANSITIONS.includes(plan.transition) ? plan.transition : 'wipe';
const ENERGY = Math.min(1, Math.max(0.3, Number(plan.energy) || 0.7));
const MOOD = ['energetic', 'calm', 'premium', 'urgent'].includes(plan.mood) ? plan.mood : 'energetic';
const FOCUS = ['salary', 'location', 'company', 'job'].includes(plan.focus) ? plan.focus : 'job';
const ICON_NAMES = ['briefcase', 'truck', 'factory', 'wrench', 'chef', 'shield', 'broom', 'cash', 'megaphone', 'hammer', 'car', 'stethoscope'];
const ICON = ICON_NAMES.includes(plan.icon) ? plan.icon : 'briefcase';
const KEYWORDS = Array.isArray(plan.keywords)
    ? plan.keywords.filter((word) => typeof word === 'string' && word.trim() !== '').slice(0, 4)
    : [];

const labels = data.labels || {};
const brand = data.brand || {};
const brandName = String(brand.name || 'Dream Job');
const brandInitials = String(brand.initials || 'DJ').slice(0, 3);
const kicker = String(labels.brand || (RTL ? 'فرص عمل بالمغرب' : "OFFRES D'EMPLOI AU MAROC"));
const greeting = RTL ? 'السلام عليكم' : 'Salam alaykoum';

// ------------------------------------------------------------------- helpers
const clamp = (value, min = 0, max = 1) => Math.min(max, Math.max(min, value));
const lerp = (a, b, t) => a + (b - a) * t;

function smoothstep(t) {
    t = clamp(t, 0, 1);
    return t * t * (3 - 2 * t);
}

function easeOutCubic(t) {
    t = clamp(t, 0, 1);
    return 1 - Math.pow(1 - t, 3);
}

function easeInOutCubic(t) {
    t = clamp(t, 0, 1);
    return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
}

function easeOutBack(t) {
    t = clamp(t, 0, 1);
    const c = 1.6;
    return 1 + (c + 1) * Math.pow(t - 1, 3) + c * Math.pow(t - 1, 2);
}

function rgb(colour) {
    const value = colour.replace('#', '');
    return [parseInt(value.slice(0, 2), 16), parseInt(value.slice(2, 4), 16), parseInt(value.slice(4, 6), 16)];
}

function rgba(colour, alpha) {
    const [r, g, b] = rgb(colour);
    return `rgba(${r},${g},${b},${alpha})`;
}

function mix(a, b, t) {
    const ca = rgb(a);
    const cb = rgb(b);
    const part = (index) => Math.round(lerp(ca[index], cb[index], clamp(t, 0, 1)));
    return `rgb(${part(0)},${part(1)},${part(2)})`;
}

function shade(colour, amount) {
    return mix(colour, amount >= 0 ? '#FFFFFF' : '#000000', Math.abs(amount));
}

function mixHex(a, b, t) {
    const ca = rgb(a);
    const cb = rgb(b);
    const part = (index) => Math.round(lerp(ca[index], cb[index], clamp(t, 0, 1)));

    return ('#' + [0, 1, 2].map((index) => part(index).toString(16).padStart(2, '0')).join('')).toUpperCase();
}

/**
 * Curated sci-fi palettes. One is picked from the video's identity (job +
 * headline + language), not from a cycling index, so two campaigns never
 * arrive in the same colour code.
 */
const PREMIUM_PALETTES = [
    { primary: '#E6C271', accent: '#F5E6C8', bg1: '#0A0C12', bg2: '#161C28' }, // or
    { primary: '#D94841', accent: '#F2A65A', bg1: '#0E0A0C', bg2: '#241318' }, // rouge cuivre
    { primary: '#3A86FF', accent: '#8ECAE6', bg1: '#070C16', bg2: '#122238' }, // bleu
    { primary: '#2FBF71', accent: '#B7E4C7', bg1: '#06110D', bg2: '#0F2A20' }, // vert
    { primary: '#CFD8E3', accent: '#F2F6FA', bg1: '#0B0D11', bg2: '#1A2029' }, // blanc platine
    { primary: '#9B5DE5', accent: '#F15BB5', bg1: '#0B0814', bg2: '#221436' }, // violet
    { primary: '#00E5FF', accent: '#7CF9FF', bg1: '#04090F', bg2: '#08222B' }, // cyan
    { primary: '#FF9F1C', accent: '#FFD166', bg1: '#0D0803', bg2: '#2A1A05' }, // ambre
    { primary: '#F72585', accent: '#FF8EC5', bg1: '#0B040C', bg2: '#2A0E1F' }, // magenta
    { primary: '#7BFF6A', accent: '#D2FF8F', bg1: '#050B05', bg2: '#12260F' }, // lime
];

// FNV-1a: stable per video, changes with the offer, never depends on order.
function identityHash(value) {
    let hash = 0x811c9dc5;

    for (let i = 0; i < value.length; i++) {
        hash ^= value.charCodeAt(i);
        hash = Math.imul(hash, 0x01000193);
    }

    return hash >>> 0;
}

const IDENTITY = [Number(data.job) || 1, data.title || '', data.language || ''].join('|');
const JOB_SEED = identityHash(IDENTITY);

function applyBrandPalette() {
    // An operator-pinned palette (L3 job card) is resolved server-side and
    // arrives as plain hex; it always wins over the per-job random pick.
    const pinned = data.look && data.look.palette && typeof data.look.palette === 'object'
        ? data.look.palette
        : null;

    if (pinned) {
        PAL.primary = hex(pinned.primary, PAL.primary);
        PAL.accent = hex(pinned.accent, PAL.accent);
        PAL.bg1 = hex(pinned.bg1, PAL.bg1);
        PAL.bg2 = mixHex(hex(pinned.bg2, PAL.bg2), PAL.primary, 0.06);

        window.__palette = { ...PAL, source: 'theme:' + String(pinned.id || 'custom') };

        return;
    }

    const index = JOB_SEED % PREMIUM_PALETTES.length;
    const chosen = PREMIUM_PALETTES[index];

    PAL.primary = chosen.primary;
    PAL.accent = chosen.accent;
    PAL.bg1 = chosen.bg1;
    PAL.bg2 = mixHex(chosen.bg2, PAL.primary, 0.06);

    // Surfaced for the render QA: proves which colours the scene really used.
    window.__palette = { ...PAL, source: 'random:' + index + ':' + JOB_SEED.toString(16) };
}

let seed = (0x9e3779b9 ^ Math.imul(JOB_SEED, 2654435761)) >>> 0;

function random() {
    seed = (seed * 1664525 + 1013904223) >>> 0;
    return seed / 4294967296;
}

function roundRectPath(g, x, y, w, h, r) {
    g.beginPath();
    g.moveTo(x + r, y);
    g.arcTo(x + w, y, x + w, y + h, r);
    g.arcTo(x + w, y + h, x, y + h, r);
    g.arcTo(x, y + h, x, y, r);
    g.arcTo(x, y, x + w, y, r);
    g.closePath();
}

function wrapText(g, text, maxWidth, font) {
    g.font = font;
    const words = String(text).split(/\s+/).filter(Boolean);
    const lines = [];
    let line = '';

    for (const word of words) {
        const test = line === '' ? word : line + ' ' + word;
        if (g.measureText(test).width > maxWidth && line !== '') {
            lines.push(line);
            line = word;
        } else {
            line = test;
        }
    }

    if (line !== '') lines.push(line);

    return lines;
}

function fitLines(g, text, maxWidth, maxLines, weight, startSize, minSize, family = FONT) {
    let size = startSize;

    for (;;) {
        const font = `${weight} ${size}px ${family}`;
        const lines = wrapText(g, text, maxWidth, font);
        if (lines.length <= maxLines || size <= minSize) {
            return { size, font, lines };
        }
        size -= 2;
    }
}

function layer(w, h, paint) {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.ceil(w));
    canvas.height = Math.max(1, Math.ceil(h));
    paint(canvas.getContext('2d'), canvas.width, canvas.height);
    return canvas;
}

function loadImageUrl(url, timeoutMs = 2000) {
    return new Promise((resolve) => {
        const image = new Image();
        const timer = setTimeout(() => resolve(null), timeoutMs);
        image.onload = () => { clearTimeout(timer); resolve(image); };
        image.onerror = () => { clearTimeout(timer); resolve(null); };
        image.src = url;
    });
}

// ------------------------------------------------------------------ the icons
const PAINTERS = {
    briefcase(g, s) {
        g.beginPath(); g.roundRect(s * 0.08, s * 0.34, s * 0.84, s * 0.52, s * 0.07); g.stroke();
        g.beginPath(); g.roundRect(s * 0.33, s * 0.18, s * 0.34, s * 0.18, s * 0.05); g.stroke();
        line(g, s, 0.08, 0.56, 0.92, 0.56);
        g.beginPath(); g.roundRect(s * 0.44, s * 0.48, s * 0.12, s * 0.16, s * 0.02); g.fill();
    },
    truck(g, s) {
        g.beginPath(); g.roundRect(s * 0.05, s * 0.36, s * 0.5, s * 0.36, s * 0.04); g.stroke();
        g.beginPath();
        g.moveTo(s * 0.6, s * 0.48); g.lineTo(s * 0.74, s * 0.48); g.lineTo(s * 0.85, s * 0.62);
        g.lineTo(s * 0.85, s * 0.72); g.lineTo(s * 0.6, s * 0.72); g.closePath(); g.stroke();
        dot(g, s, 0.25, 0.79, 0.085);
        dot(g, s, 0.7, 0.79, 0.085);
    },
    factory(g, s) {
        g.beginPath();
        g.moveTo(s * 0.08, s * 0.72); g.lineTo(s * 0.08, s * 0.42); g.lineTo(s * 0.28, s * 0.55);
        g.lineTo(s * 0.28, s * 0.42); g.lineTo(s * 0.48, s * 0.55); g.lineTo(s * 0.48, s * 0.42);
        g.lineTo(s * 0.68, s * 0.55); g.lineTo(s * 0.68, s * 0.72); g.closePath(); g.stroke();
        g.beginPath(); g.roundRect(s * 0.66, s * 0.26, s * 0.1, s * 0.28, s * 0.02); g.stroke();
        line(g, s, 0.06, 0.74, 0.94, 0.74);
        g.beginPath(); g.roundRect(s * 0.22, s * 0.6, s * 0.1, s * 0.12, s * 0.02); g.stroke();
    },
    wrench(g, s) {
        g.lineWidth *= 1.7;
        line(g, s, 0.28, 0.76, 0.7, 0.34);
        g.beginPath(); g.arc(s * 0.74, s * 0.26, s * 0.15, Math.PI * 0.55, Math.PI * 1.95); g.stroke();
        g.beginPath(); g.arc(s * 0.24, s * 0.78, s * 0.1, 0, Math.PI * 2); g.stroke();
    },
    chef(g, s) {
        g.beginPath();
        g.arc(s * 0.3, s * 0.34, s * 0.15, Math.PI * 0.9, Math.PI * 2.05);
        g.arc(s * 0.5, s * 0.26, s * 0.19, Math.PI * 1.1, Math.PI * 1.9);
        g.arc(s * 0.7, s * 0.34, s * 0.15, Math.PI * 1.0, Math.PI * 2.1);
        g.stroke();
        g.beginPath(); g.roundRect(s * 0.27, s * 0.48, s * 0.46, s * 0.13, s * 0.03); g.stroke();
        g.beginPath(); g.roundRect(s * 0.32, s * 0.61, s * 0.36, s * 0.2, s * 0.03); g.stroke();
    },
    shield(g, s) {
        g.beginPath();
        g.moveTo(s * 0.5, s * 0.08); g.lineTo(s * 0.86, s * 0.22); g.lineTo(s * 0.82, s * 0.5);
        g.lineTo(s * 0.5, s * 0.92); g.lineTo(s * 0.18, s * 0.5); g.lineTo(s * 0.14, s * 0.22);
        g.closePath(); g.stroke();
        g.beginPath(); g.moveTo(s * 0.34, s * 0.5); g.lineTo(s * 0.46, s * 0.63); g.lineTo(s * 0.68, s * 0.36); g.stroke();
    },
    broom(g, s) {
        g.lineWidth *= 1.4;
        line(g, s, 0.28, 0.16, 0.56, 0.54);
        g.lineWidth /= 1.4;
        g.beginPath();
        g.moveTo(s * 0.5, s * 0.48); g.lineTo(s * 0.78, s * 0.64); g.lineTo(s * 0.9, s * 0.9);
        g.lineTo(s * 0.62, s * 0.86); g.lineTo(s * 0.42, s * 0.64); g.closePath(); g.stroke();
        line(g, s, 0.55, 0.62, 0.72, 0.78);
        line(g, s, 0.62, 0.66, 0.8, 0.82);
    },
    cash(g, s) {
        g.beginPath(); g.roundRect(s * 0.06, s * 0.28, s * 0.88, s * 0.44, s * 0.05); g.stroke();
        g.beginPath(); g.arc(s * 0.5, s * 0.5, s * 0.13, 0, Math.PI * 2); g.stroke();
        line(g, s, 0.16, 0.4, 0.16, 0.44);
        line(g, s, 0.84, 0.56, 0.84, 0.6);
    },
    megaphone(g, s) {
        g.beginPath();
        g.moveTo(s * 0.18, s * 0.42); g.lineTo(s * 0.62, s * 0.26); g.lineTo(s * 0.62, s * 0.72);
        g.lineTo(s * 0.18, s * 0.58); g.closePath(); g.stroke();
        line(g, s, 0.36, 0.58, 0.42, 0.86);
        g.beginPath(); g.arc(s * 0.68, s * 0.5, s * 0.1, -0.9, 0.9); g.stroke();
        g.beginPath(); g.arc(s * 0.7, s * 0.5, s * 0.2, -0.9, 0.9); g.stroke();
    },
    hammer(g, s) {
        g.save();
        g.translate(s * 0.62, s * 0.26);
        g.rotate(-0.32);
        g.beginPath(); g.roundRect(-s * 0.18, -s * 0.09, s * 0.36, s * 0.18, s * 0.03); g.stroke();
        g.restore();
        g.lineWidth *= 1.5;
        line(g, s, 0.56, 0.34, 0.3, 0.84);
    },
    car(g, s) {
        g.beginPath();
        g.moveTo(s * 0.08, s * 0.62); g.lineTo(s * 0.16, s * 0.46); g.lineTo(s * 0.34, s * 0.42);
        g.lineTo(s * 0.44, s * 0.3); g.lineTo(s * 0.66, s * 0.3); g.lineTo(s * 0.76, s * 0.42);
        g.lineTo(s * 0.9, s * 0.44); g.lineTo(s * 0.94, s * 0.62); g.lineTo(s * 0.94, s * 0.7);
        g.lineTo(s * 0.08, s * 0.7); g.closePath(); g.stroke();
        line(g, s, 0.44, 0.44, 0.66, 0.44);
        dot(g, s, 0.28, 0.77, 0.08);
        dot(g, s, 0.72, 0.77, 0.08);
    },
    stethoscope(g, s) {
        g.beginPath();
        g.moveTo(s * 0.3, s * 0.1); g.lineTo(s * 0.22, s * 0.34); g.quadraticCurveTo(s * 0.2, s * 0.5, s * 0.36, s * 0.56);
        g.quadraticCurveTo(s * 0.52, s * 0.62, s * 0.58, s * 0.74);
        g.stroke();
        g.beginPath(); g.arc(s * 0.24, s * 0.09, s * 0.035, 0, Math.PI * 2); g.fill();
        g.beginPath(); g.arc(s * 0.36, s * 0.09, s * 0.035, 0, Math.PI * 2); g.fill();
        g.beginPath(); g.arc(s * 0.64, s * 0.82, s * 0.11, 0, Math.PI * 2); g.stroke();
    },
};

function line(g, s, x1, y1, x2, y2) {
    g.beginPath();
    g.moveTo(x1 * s, y1 * s);
    g.lineTo(x2 * s, y2 * s);
    g.stroke();
}

function dot(g, s, x, y, r) {
    g.beginPath();
    g.arc(x * s, y * s, r * s, 0, Math.PI * 2);
    g.stroke();
}

function paintIcon(g, name, cx, cy, size, colour, lineWidth) {
    g.save();
    g.translate(cx - size / 2, cy - size / 2);
    g.strokeStyle = colour;
    g.fillStyle = colour;
    g.lineWidth = lineWidth;
    g.lineCap = 'round';
    g.lineJoin = 'round';
    (PAINTERS[name] || PAINTERS.briefcase)(g, size);
    g.restore();
}

function paintMini(g, name, cx, cy, size, colour, lineWidth) {
    g.save();
    g.translate(cx - size / 2, cy - size / 2);
    g.strokeStyle = colour;
    g.fillStyle = colour;
    g.lineWidth = lineWidth;
    g.lineCap = 'round';
    g.lineJoin = 'round';
    (MINI[name] || MINI.contract)(g, size);
    g.restore();
}

const MINI = {
    company(g, s) {
        g.beginPath(); g.roundRect(s * 0.3, s * 0.16, s * 0.4, s * 0.68, s * 0.03); g.stroke();
        line(g, s, 0.22, 0.84, 0.78, 0.84);
        for (let row = 0; row < 3; row++) {
            g.beginPath(); g.roundRect(s * 0.4, s * 0.28 + row * s * 0.15, s * 0.08, s * 0.08, s * 0.01); g.fill();
            g.beginPath(); g.roundRect(s * 0.54, s * 0.28 + row * s * 0.15, s * 0.08, s * 0.08, s * 0.01); g.fill();
        }
    },
    location(g, s) {
        g.beginPath(); g.arc(s * 0.5, s * 0.42, s * 0.26, Math.PI * 0.85, Math.PI * 2.15); g.stroke();
        g.beginPath(); g.moveTo(s * 0.26, s * 0.5); g.lineTo(s * 0.5, s * 0.9); g.lineTo(s * 0.74, s * 0.5); g.stroke();
        g.beginPath(); g.arc(s * 0.5, s * 0.42, s * 0.09, 0, Math.PI * 2); g.fill();
    },
    contract(g, s) {
        g.beginPath(); g.roundRect(s * 0.24, s * 0.12, s * 0.52, s * 0.76, s * 0.04); g.stroke();
        line(g, s, 0.36, 0.34, 0.64, 0.34);
        line(g, s, 0.36, 0.5, 0.64, 0.5);
        line(g, s, 0.36, 0.66, 0.56, 0.66);
    },
    salary(g, s) {
        g.beginPath(); g.arc(s * 0.5, s * 0.5, s * 0.32, 0, Math.PI * 2); g.stroke();
        line(g, s, 0.38, 0.42, 0.62, 0.42);
        line(g, s, 0.38, 0.56, 0.62, 0.56);
        line(g, s, 0.5, 0.34, 0.5, 0.64);
    },
};

// ---------------------------------------------------------------- palette fx
function makeGlow(colour) {
    return layer(512, 512, (g) => {
        const gradient = g.createRadialGradient(256, 256, 0, 256, 256, 256);
        gradient.addColorStop(0, rgba(colour, 0.9));
        gradient.addColorStop(0.45, rgba(colour, 0.32));
        gradient.addColorStop(1, rgba(colour, 0));
        g.fillStyle = gradient;
        g.fillRect(0, 0, 512, 512);
    });
}

let glowPrimary = null;
let glowAccent = null;
let patternCanvas = null;
let patternFill = null;
let backgroundLayer = null;
let vignetteLayer = null;
let logoImage = null;
let textureImage = null;
let objectSprite = null;

function buildPattern() {
    const spacing = px(PATTERN === 'waves' ? 128 : 256);

    patternCanvas = layer(spacing, spacing, (g) => {
        const ink = rgba(PAL.text, 0.09);
        g.strokeStyle = ink;
        g.fillStyle = ink;
        g.lineWidth = 1;

        if (PATTERN === 'grid') {
            g.beginPath(); g.moveTo(0, 0.5); g.lineTo(spacing, 0.5); g.stroke();
            g.beginPath(); g.moveTo(0.5, 0); g.lineTo(0.5, spacing); g.stroke();
        } else if (PATTERN === 'dots') {
            g.beginPath(); g.arc(spacing / 2, spacing / 2, Math.max(1, U * 1.6), 0, Math.PI * 2); g.fill();
        } else if (PATTERN === 'diagonal') {
            g.beginPath(); g.moveTo(0, spacing); g.lineTo(spacing, 0); g.stroke();
            g.beginPath(); g.moveTo(-spacing, spacing); g.lineTo(spacing, -spacing); g.stroke();
            g.beginPath(); g.moveTo(0, spacing * 2); g.lineTo(spacing * 2, 0); g.stroke();
        } else if (PATTERN === 'waves') {
            g.beginPath();
            for (let x = 0; x <= spacing; x += 2) {
                const y = spacing / 2 + Math.sin((x / spacing) * Math.PI * 2) * spacing * 0.22;
                if (x === 0) g.moveTo(x, y); else g.lineTo(x, y);
            }
            g.stroke();
        }
    });

    if (PATTERN !== 'none') {
        patternFill = ctx.createPattern(patternCanvas, 'repeat');
    }
}

function buildBackground() {
    backgroundLayer = layer(W, H, (g) => {
        const gradient = g.createLinearGradient(0, 0, W, H);
        gradient.addColorStop(0, PAL.bg1);
        gradient.addColorStop(0.55, mix(PAL.bg1, PAL.bg2, 0.55));
        gradient.addColorStop(1, PAL.bg2);
        g.fillStyle = gradient;
        g.fillRect(0, 0, W, H);

        // A CC0 photographic backdrop from the motion library, kept very low so
        // the picture gains material without losing its dark stage.
        if (textureImage) {
            const alpha = clamp(Number(data.texture && data.texture.alpha) || 0.12, 0.02, 0.35);
            const scale = Math.max(W / textureImage.width, H / textureImage.height);
            const tw = textureImage.width * scale;
            const th = textureImage.height * scale;
            g.save();
            g.globalAlpha = alpha;
            g.globalCompositeOperation = 'soft-light';
            g.drawImage(textureImage, (W - tw) / 2, (H - th) / 2, tw, th);
            g.restore();
            g.fillStyle = 'rgba(0,0,0,0.10)';
            g.fillRect(0, 0, W, H);
        }

        const band = g.createLinearGradient(0, 0, W, 0);
        band.addColorStop(0, rgba(PAL.primary, 0));
        band.addColorStop(0.25, rgba(PAL.primary, 0.55));
        band.addColorStop(0.75, rgba(PAL.accent, 0.55));
        band.addColorStop(1, rgba(PAL.accent, 0));
        g.fillStyle = band;
        g.fillRect(0, 0, W, px(4));
    });

    vignetteLayer = layer(W, H, (g) => {
        const radial = g.createRadialGradient(W / 2, H / 2, H * 0.35, W / 2, H / 2, H * 0.95);
        radial.addColorStop(0, 'rgba(0,0,0,0)');
        radial.addColorStop(1, 'rgba(0,0,0,0.55)');
        g.fillStyle = radial;
        g.fillRect(0, 0, W, H);
    });
}

// ------------------------------------------------------------------ geometry
const M = px(72);
const frameH = px(904);
const frameW = Math.round(frameH * 2 / 3);
const frameY = px(56);
const frameX = RTL ? M : W - M - frameW;
const panelX = RTL ? frameX + frameW + px(64) : M;
const panelW = RTL ? W - M - panelX : frameX - M - px(64);
const textX = RTL ? panelX + panelW : panelX;
const align = RTL ? 'right' : 'left';

const titleTop = px(236);
const factsTop = px(462);
const cellGap = px(16);
const cellW = Math.round((panelW - cellGap) / 2);
const cellH = px(104);
const ctaY = px(900);
const ctaH = px(64);
const captionBottom = ctaY - px(24);
const momentTop = px(126);
const momentH = px(52);
const eqY = frameY + frameH + px(28);

let frameBg = null;
let frameBorder = null;
let frameScrim = null;
let headerLayer = null;
let kickerLayer = null;
let titleLayer = null;
let titleWords = [];
let titleBlockHeight = 0;
let titleWidth = 0;
let factLayers = [];
let ctaLayer = null;
let ctaWidth = 0;
let endCardLayer = null;
let donationQr = null;
let progressGradient = null;
let grainLayer = null;
let grainPattern = null;

function buildStatics() {
    const probe = layer(8, 8, () => {}).getContext('2d');

    frameBg = frameBg || (() => {
        // Backdrop of the avatar stage: stays deep and cool, the brand colour
        // arrives through the halo behind the character, never as a grey wash.
        const gradient = ctx.createLinearGradient(0, frameY, 0, frameY + frameH);
        gradient.addColorStop(0, mix(PAL.bg2, PAL.bg1, 0.45));
        gradient.addColorStop(0.55, mix(PAL.bg1, PAL.bg2, 0.55));
        gradient.addColorStop(1, mix(PAL.bg1, '#000000', 0.25));
        return gradient;
    })();

    frameBorder = (() => {
        const gradient = ctx.createLinearGradient(frameX, frameY, frameX + frameW, frameY + frameH);
        gradient.addColorStop(0, rgba(PAL.primary, 0.85));
        gradient.addColorStop(0.5, rgba(PAL.text, 0.18));
        gradient.addColorStop(1, rgba(PAL.accent, 0.7));
        return gradient;
    })();

    frameScrim = (() => {
        const gradient = ctx.createLinearGradient(0, frameY + frameH - px(320), 0, frameY + frameH);
        gradient.addColorStop(0, rgba(PAL.bg1, 0));
        gradient.addColorStop(1, rgba(PAL.bg1, 0.72));
        return gradient;
    })();

    progressGradient = (() => {
        const gradient = ctx.createLinearGradient(0, 0, W, 0);
        gradient.addColorStop(0, PAL.primary);
        gradient.addColorStop(0.6, mix(PAL.primary, PAL.accent, 0.5));
        gradient.addColorStop(1, PAL.accent);
        return gradient;
    })();

    // ---- header
    const headerH = px(124);
    headerLayer = layer(W, headerH, (g) => {
        const badge = px(78);
        const by = px(0);

        g.save();
        g.direction = RTL ? 'rtl' : 'ltr';
        g.textAlign = align;
        g.textBaseline = 'alphabetic';

        const bx = RTL ? W - M - badge : M;

        if (logoImage) {
            const ratio = logoImage.width / logoImage.height || 1;
            const dw = ratio > 1 ? badge : badge * ratio;
            const dh = ratio > 1 ? badge / ratio : badge;
            g.drawImage(logoImage, bx + (badge - dw) / 2, by + (badge - dh) / 2, dw, dh);
        } else {
            roundRectPath(g, bx, by, badge, badge, px(16));
            g.fillStyle = rgba(PAL.primary, 0.14);
            g.fill();
            g.strokeStyle = rgba(PAL.primary, 0.5);
            g.lineWidth = 1.5;
            g.stroke();
            g.font = `800 ${px(30)}px ${FONT}`;
            g.fillStyle = PAL.primary;
            g.textAlign = 'center';
            g.fillText(brandInitials, bx + badge / 2, by + badge / 2 + px(10));
            g.textAlign = align;
        }

        const tx = RTL ? bx - px(20) : bx + badge + px(18);
        g.font = `800 ${px(36)}px ${DISPLAY}`;
        g.fillStyle = PAL.text;
        g.fillText(brandName, tx, by + px(42));

        g.font = `600 ${px(15)}px ${FONT}`;
        g.fillStyle = rgba(PAL.primary, 0.95);
        if ('letterSpacing' in g) g.letterSpacing = px(3) + 'px';
        g.fillText(kicker.toUpperCase(), tx, by + px(70));
        if ('letterSpacing' in g) g.letterSpacing = '0px';

        const pillW = px(58);
        const pillH = px(34);
        const pillX = RTL ? frameX + frameW + px(24) : frameX - px(24) - pillW;
        roundRectPath(g, pillX, by + px(10), pillW, pillH, pillH / 2);
        g.fillStyle = rgba(PAL.primary, 0.16);
        g.fill();
        g.strokeStyle = rgba(PAL.primary, 0.55);
        g.lineWidth = 1.2;
        g.stroke();
        g.font = `700 ${px(15)}px ${FONT}`;
        g.fillStyle = mix(PAL.primary, '#FFFFFF', 0.35);
        g.textAlign = 'center';
        g.fillText(RTL ? 'AR' : 'FR', pillX + pillW / 2, by + px(10) + pillH / 2 + px(5));
        g.restore();
    });

    // ---- kicker (also the slot the keyword moments crossfade into)
    kickerLayer = layer(panelW, momentH, (g) => {
        const badge = px(36);
        const bx = RTL ? panelW - badge : 0;

        roundRectPath(g, bx, (momentH - badge) / 2, badge, badge, px(10));
        g.fillStyle = rgba(PAL.primary, 0.16);
        g.fill();
        g.strokeStyle = rgba(PAL.primary, 0.5);
        g.lineWidth = 1.2;
        g.stroke();
        paintIcon(g, ICON, bx + badge / 2, momentH / 2, px(20), PAL.primary, px(1.7));

        g.save();
        g.direction = RTL ? 'rtl' : 'ltr';
        g.textAlign = align;
        g.textBaseline = 'middle';
        g.font = `700 ${px(18)}px ${FONT}`;
        g.fillStyle = rgba(PAL.text, 0.78);
        if ('letterSpacing' in g) g.letterSpacing = px(3) + 'px';
        g.fillText(String(labels.offer || "L'OFFRE").toUpperCase(), RTL ? panelW - badge - px(16) : badge + px(16), momentH / 2 + px(1));
        if ('letterSpacing' in g) g.letterSpacing = '0px';
        g.restore();
    });

    // ---- title: one canvas per word, so the reveal is kinetic (word by word)
    // instead of a single wipe over a frozen block.
    const titleFit = fitLines(probe, artText(String(data.title || '')), panelW, 3, ART.weight, px(56), px(42), DISPLAY);
    const titleLine = Math.round(titleFit.size * 1.14);
    titleWidth = panelW;
    titleWords = [];

    probe.save();
    probe.font = titleFit.font;
    probe.direction = RTL ? 'rtl' : 'ltr';

    const spaceWidth = probe.measureText(' ').width;
    const trackingPx = px(ART.tracking * 0.35);

    titleFit.lines.forEach((line, lineIndex) => {
        const words = String(line).split(/\s+/).filter(Boolean);
        const lineTop = titleTop + lineIndex * titleLine;
        let cursor = 0;

        for (const word of words) {
            const wordWidth = probe.measureText(word).width;

            if (wordWidth <= 0) {
                cursor += spaceWidth;
                continue;
            }

            const isLast = lineIndex === titleFit.lines.length - 1 && word === words[words.length - 1];
            const canvas = layer(Math.ceil(wordWidth) + 6, Math.ceil(titleFit.size * 1.3), (g) => {
                g.textAlign = 'left';
                g.textBaseline = 'alphabetic';
                g.font = titleFit.font;
                g.fillStyle = isLast ? PAL.accent : PAL.text;
                if ('letterSpacing' in g) g.letterSpacing = trackingPx + 'px';
                g.fillText(word, 3, titleFit.size);
            });

            titleWords.push({
                canvas,
                x: RTL ? panelX + panelW - cursor - wordWidth : panelX + cursor,
                y: lineTop - titleFit.size * 0.06,
            });

            cursor += wordWidth + spaceWidth;
        }
    });

    probe.restore();
    titleLayer = null;
    titleBlockHeight = titleLine * titleFit.lines.length + px(20);

    // ---- facts
    factLayers = [];
    const factDefs = [
        { key: 'company', label: labels.position || 'POSTE', icon: 'company' },
        { key: 'location', label: labels.location || 'VILLE', icon: 'location' },
        { key: 'contract', label: labels.contract || 'CONTRAT', icon: 'contract' },
        { key: 'salary', label: labels.salary || 'SALAIRE', icon: 'salary' },
    ].filter((fact) => String((data.facts || {})[fact.key] || '').trim() !== '');

    const focusKey = FOCUS === 'salary' ? 'salary' : (FOCUS === 'location' ? 'location' : (FOCUS === 'company' ? 'company' : 'job'));

    factDefs.slice(0, 4).forEach((fact, index) => {
        const value = String(data.facts[fact.key] || '').trim();
        const highlighted = fact.key === focusKey;
        const canvas = layer(cellW, cellH, (g) => {
            const fill = g.createLinearGradient(0, 0, 0, cellH);
            fill.addColorStop(0, highlighted ? rgba(PAL.primary, 0.2) : rgba(PAL.text, 0.075));
            fill.addColorStop(1, highlighted ? rgba(PAL.primary, 0.07) : rgba(PAL.text, 0.025));
            roundRectPath(g, 1, 1, cellW - 2, cellH - 2, px(16));
            g.fillStyle = fill;
            g.fill();
            g.strokeStyle = highlighted ? rgba(PAL.primary, 0.6) : rgba(PAL.text, 0.12);
            g.lineWidth = highlighted ? 2 : 1;
            g.stroke();

            // Accent rail on the reading edge: a small premium cue that
            // survives at thumbnail size.
            const railX = RTL ? cellW - px(6) : px(4);
            roundRectPath(g, railX, px(18), px(3), cellH - px(36), px(2));
            g.fillStyle = highlighted ? PAL.accent : rgba(PAL.primary, 0.35);
            g.fill();

            paintMini(g, fact.icon, px(34), cellH / 2, px(28), highlighted ? PAL.primary : rgba(PAL.text, 0.6), px(2));

            g.save();
            g.direction = RTL ? 'rtl' : 'ltr';
            g.textAlign = align;
            g.textBaseline = 'alphabetic';
            const tx = RTL ? cellW - px(62) : px(62);
            const maxText = cellW - px(116);

            g.font = `600 ${px(14)}px ${FONT}`;
            g.fillStyle = rgba(PAL.text, 0.6);
            if ('letterSpacing' in g) g.letterSpacing = px(1.6) + 'px';
            g.fillText(fact.label.toUpperCase(), tx, px(32));
            if ('letterSpacing' in g) g.letterSpacing = '0px';

            const fit = fitLines(g, value, maxText, 1, 700, px(30), px(20));
            g.font = fit.font;
            g.fillStyle = PAL.text;
            g.fillText(fit.lines[0] || '', tx, px(76));
            g.restore();
        });

        const col = index % 2;
        const row = Math.floor(index / 2);
        factLayers.push({
            canvas,
            x: RTL ? panelX + panelW - cellW - col * (cellW + cellGap) : panelX + col * (cellW + cellGap),
            y: factsTop + row * (cellH + cellGap),
        });
    });

    // ---- CTA pill
    const ctaText = String(labels.cta || '');
    probe.font = `700 ${px(23)}px ${FONT}`;
    ctaWidth = Math.min(panelW, Math.ceil(probe.measureText(ctaText).width) + px(86));
    ctaLayer = layer(ctaWidth, ctaH, (g) => {
        const gradient = g.createLinearGradient(0, 0, ctaWidth, 0);
        gradient.addColorStop(0, PAL.primary);
        gradient.addColorStop(1, mix(PAL.primary, PAL.accent, 0.55));
        roundRectPath(g, 0, 0, ctaWidth, ctaH, ctaH / 2);
        g.fillStyle = gradient;
        g.fill();

        g.save();
        g.direction = RTL ? 'rtl' : 'ltr';
        g.textAlign = 'center';
        g.textBaseline = 'middle';
        g.font = `700 ${px(23)}px ${FONT}`;
        g.fillStyle = mix(PAL.bg1, '#000000', 0.25);
        g.fillText(ctaText, ctaWidth / 2, ctaH / 2 + px(1));
        g.restore();
    });

    // ---- end card (donation QR when available, subscribe / like / share)
    const endHeight = DONATION ? px(396) : cellH * 2 + cellGap;
    endCardLayer = layer(panelW, endHeight, (g) => {
        const cardFill = g.createLinearGradient(0, 0, panelW, endHeight);
        cardFill.addColorStop(0, mix(PAL.bg2, PAL.bg1, 0.5));
        cardFill.addColorStop(0.55, rgba(PAL.bg1, 0.98));
        cardFill.addColorStop(1, mix(PAL.bg1, '#000000', 0.18));
        roundRectPath(g, 0, 0, panelW, endHeight, px(24));
        g.fillStyle = cardFill;
        g.fill();

        g.save();
        roundRectPath(g, 0, 0, panelW, endHeight, px(24));
        g.clip();
        const sheen = g.createLinearGradient(0, 0, 0, px(110));
        sheen.addColorStop(0, rgba('#FFFFFF', 0.09));
        sheen.addColorStop(1, rgba('#FFFFFF', 0));
        g.fillStyle = sheen;
        g.fillRect(0, 0, panelW, px(110));
        g.restore();

        const cardStroke = g.createLinearGradient(0, 0, panelW, endHeight);
        cardStroke.addColorStop(0, rgba(PAL.primary, 0.72));
        cardStroke.addColorStop(0.5, rgba(PAL.text, 0.16));
        cardStroke.addColorStop(1, rgba(PAL.accent, 0.55));
        roundRectPath(g, 1, 1, panelW - 2, endHeight - 2, px(23));
        g.strokeStyle = cardStroke;
        g.lineWidth = 2;
        g.stroke();

        const padX = px(30);
        const qrBox = px(196);
        const qrX = RTL ? padX : panelW - padX - qrBox;
        const qrY = px(26);

        g.save();
        g.direction = RTL ? 'rtl' : 'ltr';
        g.textAlign = align;

        if (DONATION) {
            // White plate: the QR was exported for print and must keep a
            // quiet zone even on the dark end card.
            g.save();
            g.shadowColor = rgba(PAL.accent, 0.35);
            g.shadowBlur = px(26);
            roundRectPath(g, qrX, qrY, qrBox, qrBox, px(18));
            g.fillStyle = '#FFFFFF';
            g.fill();
            g.restore();

            if (donationQr) {
                g.drawImage(donationQr, qrX + px(10), qrY + px(10), qrBox - px(20), qrBox - px(20));
            } else {
                g.font = `800 ${px(40)}px ${FONT}`;
                g.fillStyle = mix(PAL.primary, '#000000', 0.35);
                g.textAlign = 'center';
                g.fillText('QR', qrX + qrBox / 2, qrY + qrBox / 2 + px(14));
                g.textAlign = align;
            }

            g.font = `600 ${px(16)}px ${FONT}`;
            g.fillStyle = rgba(PAL.text, 0.68);
            g.textAlign = 'center';
            g.fillText(String(DONATION.qr_label || ''), qrX + qrBox / 2, qrY + qrBox + px(26));
            g.textAlign = align;

            const textX = RTL ? panelW - padX : padX;
            const textW = panelW - padX * 2 - qrBox - px(28);

            const headingFit = fitLines(g, String(DONATION.heading || ''), textW, 2, 800, px(38), px(28));
            g.font = headingFit.font;
            g.fillStyle = PAL.text;
            let headingY = px(66);
            for (const lineText of headingFit.lines) {
                g.fillText(lineText, textX, headingY);
                headingY += headingFit.size * 1.18;
            }

            const bodyTop = headingY + px(4);
            const bodyFit = fitLines(g, String(DONATION.body || ''), textW, 2, 600, px(24), px(18));
            g.font = bodyFit.font;
            g.fillStyle = rgba(PAL.text, 0.78);
            let bodyY = bodyTop + bodyFit.size;
            for (const lineText of bodyFit.lines) {
                g.fillText(lineText, textX, bodyY);
                bodyY += bodyFit.size * 1.22;
            }

            g.direction = 'ltr';
            g.font = `700 ${px(19)}px ${FONT}`;
            g.fillStyle = PAL.accent;
            g.fillText(String(DONATION.url_label || ''), RTL ? panelW - padX : textX, bodyY + px(10));
            g.direction = RTL ? 'rtl' : 'ltr';
        } else {
            const heading = RTL ? 'انضم إلى القناة' : 'Rejoins la chaîne';
            const sub = RTL ? 'عرض جديد كل يوم' : 'Une nouvelle offre chaque jour';
            g.font = `800 ${px(30)}px ${FONT}`;
            g.fillStyle = PAL.text;
            g.fillText(heading, RTL ? panelW - padX : padX, px(46));
            g.font = `600 ${px(17)}px ${FONT}`;
            g.fillStyle = rgba(PAL.text, 0.62);
            g.fillText(sub, RTL ? panelW - padX : padX, px(76));
        }

        const chipGap = px(14);
        const chipW = Math.floor((panelW - px(60) - chipGap * 2) / 3);
        const chipH = px(80);
        const chipY = DONATION ? px(288) : px(92);
        const chips = [
            { label: labels.subscribe || (RTL ? 'اشترك' : "Abonne-toi"), icon: 'bell' },
            { label: labels.like || (RTL ? 'أعجبني' : 'Like'), icon: 'heart' },
            { label: labels.share || (RTL ? 'شارك' : 'Partage'), icon: 'share' },
        ];

        chips.forEach((chip, index) => {
            const x = RTL
                ? panelW - padX - chipW - index * (chipW + chipGap)
                : padX + index * (chipW + chipGap);
            roundRectPath(g, x, chipY, chipW, chipH, px(16));
            g.fillStyle = index === 0 ? rgba(PAL.primary, 0.22) : rgba(PAL.text, 0.065);
            g.fill();
            g.strokeStyle = index === 0 ? rgba(PAL.primary, 0.75) : rgba(PAL.text, 0.15);
            g.lineWidth = 1.5;
            g.stroke();

            const iconX = RTL ? x + chipW - px(32) : x + px(32);
            drawActionIcon(g, chip.icon, iconX, chipY + chipH / 2, px(26), index === 0 ? PAL.primary : PAL.text);

            g.font = `700 ${px(22)}px ${FONT}`;
            g.fillStyle = index === 0 ? mix(PAL.primary, '#FFFFFF', 0.5) : PAL.text;
            g.textAlign = align;
            g.fillText(chip.label, RTL ? iconX - px(22) : iconX + px(22), chipY + chipH / 2 + px(8));
            g.textAlign = align;
        });

        g.restore();
    });

    // ---- film grain: static noise tile at low alpha for a premium
    // print-like texture instead of flat vector fills
    if (!grainLayer) {
        const size = px(256);
        let state = 0x51ed270b >>> 0;
        const rnd = () => (state = (state * 1664525 + 1013904223) >>> 0) / 4294967296;

        grainLayer = layer(size, size, (g) => {
            const image = g.createImageData(size, size);

            for (let i = 0; i < image.data.length; i += 4) {
                const value = 110 + Math.round(rnd() * 90);
                image.data[i] = value;
                image.data[i + 1] = value;
                image.data[i + 2] = value;
                image.data[i + 3] = 16 + Math.round(rnd() * 18);
            }

            g.putImageData(image, 0, 0);
        });

        grainPattern = ctx.createPattern(grainLayer, 'repeat');
    }
}

function drawActionIcon(g, name, cx, cy, size, colour) {
    g.save();
    g.strokeStyle = colour;
    g.fillStyle = colour;
    g.lineWidth = Math.max(1.6, size * 0.09);
    g.lineCap = 'round';
    g.lineJoin = 'round';
    const s = size;

    if (name === 'bell') {
        g.beginPath();
        g.moveTo(cx - s * 0.34, cy + s * 0.12);
        g.quadraticCurveTo(cx - s * 0.3, cy - s * 0.34, cx, cy - s * 0.4);
        g.quadraticCurveTo(cx + s * 0.3, cy - s * 0.34, cx + s * 0.34, cy + s * 0.12);
        g.closePath();
        g.stroke();
        g.beginPath(); g.arc(cx, cy + s * 0.22, s * 0.09, 0, Math.PI * 2); g.fill();
    } else if (name === 'heart') {
        g.beginPath();
        g.moveTo(cx, cy + s * 0.34);
        g.bezierCurveTo(cx - s * 0.52, cy - s * 0.02, cx - s * 0.32, cy - s * 0.44, cx, cy - s * 0.16);
        g.bezierCurveTo(cx + s * 0.32, cy - s * 0.44, cx + s * 0.52, cy - s * 0.02, cx, cy + s * 0.34);
        g.stroke();
    } else {
        g.beginPath();
        g.moveTo(cx - s * 0.34, cy - s * 0.02);
        g.lineTo(cx + s * 0.3, cy - s * 0.02);
        g.moveTo(cx + s * 0.1, cy - s * 0.24);
        g.lineTo(cx + s * 0.33, cy - s * 0.02);
        g.lineTo(cx + s * 0.1, cy + s * 0.2);
        g.stroke();
    }

    g.restore();
}

// ------------------------------------------------------------------- captions
const HARAKAT = /[\u0610-\u061A\u064B-\u065F\u0670\u06D6-\u06ED\u0640]/g;

function normalise(text) {
    return String(text).toLowerCase().replace(HARAKAT, '').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
}

function captionWeight(text) {
    const spoken = normalise(text).replace(/\s+/g, '');
    const pauses = (text.match(/[.!?؟،:,;…]/gu) || []).length;
    return Math.max(1, spoken.length + pauses * 6);
}

const WEAK_START = /^(et|ou|mais|donc|car|ni|or|à|au|aux|de|du|des|d'|l'|le|la|les|un|une|en|dans|sur|pour|avec|sans|par|chez|في|من|إلى|على|مع|هذه|هذا)\b/i;

function splitCaptionText(text, limit) {
    const pieces = [];
    let rest = String(text).trim();

    while (rest.length > limit) {
        let cut = -1;
        const window = rest.slice(0, limit + 1);
        const clause = window.match(/^.*[؟،:,;]/u);

        if (clause && clause[0].trim().length >= 40) {
            cut = clause[0].length;
        }

        if (cut === -1) {
            cut = rest.lastIndexOf(' ', limit);
            if (cut < limit * 0.5) cut = limit;
        }

        let head = rest.slice(0, cut).trim();

        if (!/[.!?…؟]$/.test(head)) {
            head = head.replace(/[؟،:,;]+$/u, '') + '…';
        }

        if (head !== '') pieces.push(head);
        rest = rest.slice(cut).trim();
    }

    if (rest !== '') pieces.push(rest);

    // A chunk never starts with a bare preposition/conjunction: it would be
    // read on its own while the voice carries on.
    const merged = [];
    for (const piece of pieces) {
        if (merged.length > 0 && WEAK_START.test(piece) && piece.length < 34) {
            merged[merged.length - 1] = merged[merged.length - 1].replace(/…$/, '') + ' ' + piece;
        } else {
            merged.push(piece);
        }
    }

    // Avoid a short orphan tail on screen.
    if (merged.length > 1 && merged[merged.length - 1].length < 18) {
        const tail = merged.pop();
        merged[merged.length - 1] = merged[merged.length - 1].replace(/…$/, '') + ' ' + tail;
    }

    return merged;
}

function buildCaptionChunks(sections, fullText) {
    const chunks = [];
    const source = Array.isArray(sections) && sections.length > 0
        ? sections
        : String(fullText || '').split(/\n{2,}/);

    for (const section of source) {
        const clean = String(section).replace(/\s+/g, ' ').trim();
        if (clean === '') continue;

        const sentences = clean.match(/[^.!?؟]+[.!?؟]+[»"']?\s*|[^.!?؟]+$/gu) || [clean];

        for (const sentence of sentences) {
            for (const piece of splitCaptionText(sentence.trim(), 150)) {
                if (piece !== '') chunks.push(piece);
            }
        }
    }

    return chunks;
}

/**
 * Audio-anchored timing: chunks are first placed by spoken weight, then every
 * boundary is snapped to the quietest point of the RMS envelope around it, so
 * captions follow the real pauses of the narration instead of a flat ratio.
 */
function buildCaptionTimeline(chunks, levels, hop, duration) {
    if (chunks.length === 0) {
        return { entries: [], speechStart: 0, speechEnd: duration };
    }

    let first = 0;
    let last = levels.length - 1;
    const threshold = 0.055;

    while (first < levels.length && levels[first] < threshold) first++;
    while (last > first && levels[last] < threshold) last--;

    const speechStart = clamp(first * hop - 0.12, 0, duration);
    const speechEnd = clamp(last * hop + 0.2, speechStart + 1, duration);
    const span = Math.max(1, speechEnd - speechStart);

    const weights = chunks.map(captionWeight);
    const total = weights.reduce((sum, weight) => sum + weight, 0) || 1;

    const bounds = [speechStart];
    let cumulative = 0;

    for (let i = 0; i < chunks.length - 1; i++) {
        cumulative += weights[i];
        bounds.push(speechStart + span * (cumulative / total));
    }
    bounds.push(speechEnd);

    const energy = (seconds) => {
        const centre = Math.round(seconds / hop);
        let sum = 0;
        let count = 0;
        for (let i = centre - 6; i <= centre + 6; i++) {
            if (i >= 0 && i < levels.length) {
                sum += levels[i];
                count++;
            }
        }
        return count > 0 ? sum / count : 0;
    };

    for (let i = 1; i < bounds.length - 1; i++) {
        const predicted = bounds[i];
        const low = Math.max(bounds[i - 1] + 1.1, predicted - 0.9);
        const high = Math.min(bounds[i + 1] - 0.7, predicted + 0.9);
        let best = predicted;
        let bestScore = Infinity;

        for (let t = low; t <= high; t += hop) {
            const score = energy(t) + Math.abs(t - predicted) * 0.03;
            if (score < bestScore) {
                bestScore = score;
                best = t;
            }
        }

        bounds[i] = best;
    }

    const entries = chunks.map((text, index) => ({
        text,
        start: bounds[index],
        end: bounds[index + 1],
    }));

    // Keep boundaries strictly rising after snapping.
    for (let i = 1; i < entries.length; i++) {
        if (entries[i].start <= entries[i - 1].start + 0.3) {
            entries[i].start = entries[i - 1].start + 0.3;
        }
        entries[i - 1].end = entries[i].start;
    }

    return { entries, speechStart, speechEnd };
}

let captionEntries = [];
let captionLayers = new Map();

function captionLayer(entry) {
    if (captionLayers.has(entry)) return captionLayers.get(entry);

    const probe = layer(8, 8, () => {}).getContext('2d');
    const maxText = panelW - px(64);
    const fit = fitLines(probe, entry.text, maxText, 3, 600, px(35), px(25));
    const lineHeight = Math.round(fit.size * 1.32);
    const boxH = fit.lines.length * lineHeight + px(34);

    const canvas = layer(panelW, boxH, (g) => {
        roundRectPath(g, 0, 0, panelW, boxH, px(16));
        g.fillStyle = rgba(PAL.bg1, 0.94);
        g.fill();
        g.strokeStyle = rgba(PAL.primary, 0.22);
        g.lineWidth = 1.2;
        g.stroke();

        const barX = RTL ? panelW - px(5) : px(1);
        roundRectPath(g, barX, px(12), px(4), boxH - px(24), px(2));
        g.fillStyle = PAL.primary;
        g.fill();

        g.save();
        g.direction = RTL ? 'rtl' : 'ltr';
        g.textAlign = align;
        g.textBaseline = 'alphabetic';
        g.font = fit.font;
        g.fillStyle = PAL.text;

        let y = px(17) + fit.size;
        for (const textLine of fit.lines) {
            g.fillText(textLine, RTL ? panelW - px(28) : px(26), y);
            y += lineHeight;
        }
        g.restore();
    });

    captionLayers.set(entry, canvas);
    return canvas;
}

// ------------------------------------------------------------------- moments
let moments = [];

function buildMoments(entries) {
    const taken = new Set();

    for (const keyword of KEYWORDS) {
        const needle = normalise(keyword);
        if (needle === '') continue;

        for (let i = 0; i < entries.length; i++) {
            if (!normalise(entries[i].text).includes(needle)) continue;
            if (taken.has(i)) break;

            taken.add(i);
            moments.push({
                label: keyword,
                start: entries[i].start + 0.1,
                end: Math.min(entries[i].end, entries[i].start + 3.0),
                layer: buildMomentLayer(keyword),
            });
            break;
        }
    }

    moments.sort((a, b) => a.start - b.start);
}

function buildMomentLayer(keyword) {
    const probe = layer(8, 8, () => {}).getContext('2d');
    probe.font = `700 ${px(24)}px ${FONT}`;
    const maxW = panelW - px(180);
    const fit = fitLines(probe, keyword, maxW, 1, 700, px(24), px(18));
    const width = Math.min(panelW, Math.ceil(probe.measureText(fit.lines[0] || keyword).width) + px(118));

    return layer(width, momentH, (g) => {
        roundRectPath(g, 0, 0, width, momentH, momentH / 2);
        g.fillStyle = rgba(PAL.bg1, 0.97);
        g.fill();
        g.strokeStyle = rgba(PAL.accent, 0.55);
        g.lineWidth = 1.5;
        g.stroke();

        paintIcon(g, ICON, RTL ? width - px(34) : px(34), momentH / 2, px(26), PAL.accent, px(2));

        g.save();
        g.direction = RTL ? 'rtl' : 'ltr';
        g.textAlign = align;
        g.textBaseline = 'middle';
        g.font = fit.font;
        g.fillStyle = PAL.text;
        g.fillText(fit.lines[0] || keyword, RTL ? width - px(60) : px(60), momentH / 2 + px(1));
        g.restore();
    });
}

// --------------------------------------------------------------------- audio
async function loadEnvelope(url) {
    const response = await fetch(url);
    if (!response.ok) throw new Error('audio fetch failed: HTTP ' + response.status);

    const bytes = await response.arrayBuffer();
    const Offline = window.OfflineAudioContext || window.webkitOfflineAudioContext;
    if (!Offline) throw new Error('OfflineAudioContext unavailable');

    const offline = new Offline(1, 1, 44100);
    const buffer = await offline.decodeAudioData(bytes);
    const samples = buffer.getChannelData(0);
    const envelope = extractEnvelope(samples, buffer.sampleRate);
    if (Number.isFinite(buffer.duration) && buffer.duration > 0) {
        envelope.duration = buffer.duration;
    }
    return envelope;
}

// -------------------------------------------------------------------- avatar
const avatar = { ready: false, error: null };
let player = null;
let pose = null;
let poseBase = null;

// ----------------------------------------------------------------- 3D ambience
let scene3d = null;

function drawAmbient3d(t) {
    if (!scene3d) return;

    try {
        scene3d.render(t, levelAt(t));
        ctx.save();
        // Shards belong to the avatar stage. Clipping in the gap between the
        // portrait and the copy keeps them from drifting under the type.
        ctx.beginPath();
        if (RTL) {
            ctx.rect(0, 0, frameX + frameW + px(48), H);
        } else {
            ctx.rect(frameX - px(48), 0, W - frameX + px(48), H);
        }
        ctx.clip();
        ctx.globalAlpha = 0.55;
        ctx.drawImage(scene3d.canvas, 0, 0, W, H);
        ctx.restore();
    } catch (err) {
        console.log('[3d] disabled: ' + (err && err.message ? err.message : err));
        scene3d = null;
    }
}

// Scripted performance state (advanced once per rendered frame).
const act = {
    eyeX: 0,
    eyeY: 0,
    smile: 0.1,
    brow: 0.08,
    mouth: 0,
    live: 0,
    loud: 0,
    vowel: 0,
    silence: true,
    lipsync: createLipSync(),
    sacX: 0,
    sacY: 0,
    sacAt: 0,
    blinkIndex: 0,
    chapterIndex: 0,
    momentIndex: 0,
    levelIndex: 0,
};

let envelope = null;
let blinks = [];
let nods = [];
let totalDuration = 0;
let ctaStart = null;

function levelAt(t) {
    return envelopeLevelAt(envelope, t);
}

function brightAt(t) {
    return envelopeBrightAt(envelope, t);
}

// Incommensurate sines: reads as organic sway, stays a pure function of t so
// any frame can be re-rendered identically.
function drift(t, a, b, c) {
    return 0.58 * Math.sin(t * a) + 0.27 * Math.sin(t * b + 1.7) + 0.15 * Math.sin(t * c + 3.9);
}

function scheduleBlinks() {
    blinks = [];
    let t = 0.9;
    const end = totalDuration + 0.5;

    while (t < end) {
        blinks.push(t);
        if (random() < 0.24) blinks.push(t + 0.26);
        t += 2.1 + random() * 2.8;
    }
}

function scheduleNods() {
    nods = [{ at: 0.85, amp: 7 }, { at: 1.45, amp: 3.5 }];
    if (ctaStart !== null) nods.push({ at: ctaStart + 0.25, amp: 9 }, { at: ctaStart + 0.85, amp: 6.5 });
    for (const moment of moments) nods.push({ at: moment.start + 0.15, amp: 4.5 });
    for (let i = 3; i < captionEntries.length; i += 4) nods.push({ at: captionEntries[i].start + 0.1, amp: 3 });
}

function emphasisOf(entry) {
    if (!entry) return 0;
    if (entry.emphasis === undefined) {
        entry.emphasis = /\d/.test(entry.text)
            || /salaire|dh\b|mad\b|درهم|ألف|تجربة|خبرة|expérience|salaire/iu.test(entry.text) ? 1 : 0;
    }
    return entry.emphasis;
}

function currentChapter(t) {
    while (act.chapterIndex < captionEntries.length - 1 && captionEntries[act.chapterIndex].end < t) {
        act.chapterIndex++;
    }
    return captionEntries[act.chapterIndex] || null;
}

function currentMoment(t) {
    while (act.momentIndex < moments.length && moments[act.momentIndex].end < t - 0.4) {
        act.momentIndex++;
    }
    const moment = moments[act.momentIndex];
    return moment && t >= moment.start - 0.15 && t <= moment.end ? moment : null;
}

function avatarFrame(t, dt) {
    // blinks
    while (act.blinkIndex < blinks.length && blinks[act.blinkIndex] < t - 0.3) act.blinkIndex++;
    let open = 1;
    for (let i = act.blinkIndex; i < blinks.length && blinks[i] < t + 0.2; i++) {
        const u = (t - blinks[i]) / 0.16;
        if (u > 0 && u < 1) open = Math.min(open, 1 - Math.sin(Math.PI * u));
    }

    const chapter = currentChapter(t);
    const moment = currentMoment(t);
    // The mouth is driven by the audio itself, 20 ms ahead of the frame, so a
    // still decode/encode chain cannot drift it behind the voice.
    const lookahead = t + 0.02;
    act.loud += (levelAt(lookahead) - act.loud) * Math.min(1, dt * 12);
    const intro = t < 2.4;
    const closing = ctaStart !== null && t >= ctaStart;

    // gaze: at the viewer most of the time, with natural glances in between
    while (t >= act.sacAt) {
        const rest = random() < (intro || closing ? 0.85 : 0.6);
        act.sacX = rest ? (random() - 0.5) * 0.16 : (random() - 0.5) * 1.1;
        act.sacY = rest ? (random() - 0.5) * 0.14 : (random() - 0.5) * 0.44 - 0.02;
        act.sacAt = t + (rest ? 1.2 + random() * 1.6 : 0.6 + random() * 1.1);
    }
    const follow = 1 - Math.exp(-dt * 8);
    act.eyeX += (act.sacX - act.eyeX) * follow;
    act.eyeY += (act.sacY - act.eyeY) * follow;

    // reading: the head dips into the script at each new chunk, eyes follow
    let dip = 0;
    let readEye = 0;
    if (chapter && t >= chapter.start && chapter.end - chapter.start > 0.9) {
        const span = Math.min(1.05, (chapter.end - chapter.start) * 0.6);
        const u = (t - chapter.start - 0.1) / span;
        if (u > 0 && u < 1) {
            const w = Math.sin(Math.PI * u);
            dip = w;
            readEye = w * 0.55;
        }
    }

    let nod = 0;
    for (const entry of nods) {
        const u = (t - entry.at) / 0.8;
        if (u > 0 && u < 1) nod += entry.amp * Math.sin(Math.PI * 2 * u) * (1 - u);
    }

    // A neutral face most of the time: a closed-mouth warm expression, with a
    // slight smile only on the greeting, an offer reveal and the CTA. Anything
    // higher reads as a permanent grin.
    let smileTarget = 0.1 + 0.04 * Math.sin(t * 0.7);
    if (intro) smileTarget = 0.26;
    if (moment) smileTarget = Math.max(smileTarget, 0.22);
    if (emphasisOf(chapter)) smileTarget = Math.max(smileTarget, 0.18);
    if (closing) smileTarget = 0.38;
    act.smile += (smileTarget - act.smile) * Math.min(1, dt * 3.6);

    const browTarget = clamp(
        0.04 + act.loud * 0.16 + (moment ? 0.22 : 0) + emphasisOf(chapter) * 0.12,
        0, 1
    );
    act.brow += (browTarget - act.brow) * Math.min(1, dt * 7);

    // Lip sync: a syllable-rate jaw beat plus committed round/wide visemes.
    // The old envelope derivative flipped sign on every syllable (5-10 Hz),
    // so the rig switched mouth shapes every ~55 ms and read as a vibration.
    // The shared driver in public/assets/lipsync.js is covered by
    // verify_lipsync_motion.mjs on the real AR and FR narration WAVs.
    const drive = act.lipsync.step(
        dt,
        levelAt(t), // silence gate: the exact signal RenderQa measures
        envelopeSpeechLevel(envelope, lookahead),
        brightAt(lookahead),
    );
    act.mouth = drive.mouthOpen;
    act.vowel = drive.vowel;
    act.silence = drive.silent;
    act.articulate = drive.vowel; // télémétrie : visible depuis la boucle de rendu

    // head: real turns, nods and tilts; calm and facing the viewer in the
    // intro and on the end card, livelier while the offer is being read
    const baseYaw = 5.5 * drift(t, 0.27, 0.43, 0.11);
    const yaw = (intro || closing ? 0.4 : 1) * baseYaw
        + act.eyeX * 8
        + (intro || closing ? 0 : 1.6 * Math.sin(t * 0.5 + 0.8));
    const pitch = 2.0 * drift(t, 0.33, 0.19, 0.61)
        - dip * 11 - nod - act.loud * 1.6
        + (closing ? -2.5 : 0);
    const roll = 2.4 * Math.sin(0.12 * t + 2.1) + 1.1 * Math.sin(0.29 * t + 0.5)
        + (intro ? 1.8 * Math.sin(t * 1.1) : 0);

    const prm = poseBase;
    prm.angleX = clamp(yaw, -28, 28);
    prm.angleY = clamp(pitch, -28, 28);
    prm.angleZ = clamp(roll, -20, 20);
    prm.eyeLOpen = open;
    prm.eyeROpen = open;
    // counter-rotation keeps the eyes on the viewer while the head moves
    prm.eyeBallX = clamp(act.eyeX - prm.angleX / 32, -1, 1);
    prm.eyeBallY = clamp(act.eyeY - prm.angleY / 45 - readEye, -1, 1);
    prm.browLY = act.brow;
    prm.browRY = clamp(act.brow * 0.9 + 0.04 * Math.sin(t * 1.3), 0, 1);
    prm.mouthOpen = act.mouth;
    prm.vowel = act.vowel;
    prm.smile = act.smile;
    prm.bodyX = 3.0 * drift(t, 0.17, 0.31, 0.09);
    prm.bodyZ = (2.4 + 1.2 * act.loud) * ENERGY * Math.sin(0.21 * t + 0.4) + 1.1 * Math.sin(0.47 * t);
    prm.breath = clamp(0.5 + 0.34 * Math.sin((Math.PI * 2 * t) / 4.4) + 0.05 * Math.sin(0.9 * t), 0, 1);

    player.renderPose(pose, dt, [AVW, AVH]);
}

// --------------------------------------------------------------------- scene
let particles = [];

function buildParticles() {
    particles = [];
    const count = MOOD === 'calm' ? 16 : (MOOD === 'premium' ? 20 : 26);

    for (let i = 0; i < count; i++) {
        particles.push({
            x: random() * W,
            y: random() * H,
            r: px(1.1 + random() * 2.4),
            speed: 8 + random() * 18,
            phase: random() * Math.PI * 2,
            side: random() * 1.4,
            colour: random() < 0.6 ? PAL.primary : PAL.accent,
        });
    }
}

function drawBackground(t) {
    ctx.drawImage(backgroundLayer, 0, 0);

    if (patternFill) {
        const drift = (t * px(9)) % Math.max(1, patternCanvas.width);
        ctx.save();
        ctx.globalAlpha = 0.5;
        ctx.translate(-drift, -drift * 0.4);
        ctx.fillStyle = patternFill;
        ctx.fillRect(0, 0, W + patternCanvas.width * 2, H + patternCanvas.height * 2);
        ctx.restore();
    }

    const glowAt = (sprite, x, y, size, alpha) => {
        ctx.globalAlpha = alpha;
        ctx.drawImage(sprite, x - size / 2, y - size / 2, size, size);
        ctx.globalAlpha = 1;
    };

    glowAt(glowPrimary, W * 0.16 + Math.sin(t * 0.1) * px(80), H * 0.24 + Math.cos(t * 0.13) * px(50), px(780), 0.42);
    glowAt(glowAccent, W * 0.9, H * 0.76 + Math.cos(t * 0.11) * px(60), px(720), 0.3);

    // Cinema floor: a faint light band lifts the lower third off the flat
    // gradient, so the scene reads as a lit set instead of a poster.
    const floor = ctx.createLinearGradient(0, H * 0.58, 0, H);
    floor.addColorStop(0, rgba(PAL.primary, 0));
    floor.addColorStop(0.72, rgba(PAL.primary, 0.05));
    floor.addColorStop(1, rgba(PAL.primary, 0.11));
    ctx.fillStyle = floor;
    ctx.fillRect(0, H * 0.58, W, H * 0.42);
}

// Soft stage light behind the character plus a hairline portrait arch: it
// separates the avatar from the background and gives the frame a studio feel.
function drawStageGlow(t) {
    const cx = frameX + frameW / 2;
    const cy = frameY + frameH * 0.5;
    const breathe = 1 + 0.035 * Math.sin(t * 0.8);

    ctx.save();
    const glow = ctx.createRadialGradient(cx, cy, px(24), cx, cy, frameW * 0.98 * breathe);
    glow.addColorStop(0, rgba(PAL.primary, 0.24));
    glow.addColorStop(0.5, rgba(PAL.primary, 0.09));
    glow.addColorStop(1, rgba(PAL.primary, 0));
    ctx.fillStyle = glow;
    ctx.fillRect(frameX - frameW * 0.55, frameY - px(70), frameW * 2.1, frameH + px(150));

    const archX = frameX + px(5);
    const archY = frameY + px(12);
    const archW = frameW - px(10);
    const archH = frameH - px(26);
    roundRectPath(ctx, archX, archY, archW, archH, px(30));
    ctx.strokeStyle = rgba(PAL.primary, 0.2);
    ctx.lineWidth = px(1.4);
    ctx.stroke();

    const archGrad = ctx.createLinearGradient(archX, 0, archX + archW, 0);
    archGrad.addColorStop(0, rgba(PAL.accent, 0.55));
    archGrad.addColorStop(1, rgba(PAL.primary, 0));
    ctx.fillStyle = archGrad;
    ctx.fillRect(RTL ? archX + archW * 0.45 : archX, archY + archH - px(2), archW * 0.55, px(2));
    ctx.restore();
}

// The shards are full-bleed ambience, so they also drift behind the copy
// column. A soft scrim keeps them under the type without cutting the
// background at the frame edge.
function drawCopyScrim() {
    const x0 = RTL ? frameX + frameW : 0;
    const x1 = RTL ? W : frameX;
    const gradient = ctx.createLinearGradient(x0, 0, x1, 0);

    if (RTL) {
        gradient.addColorStop(0, rgba(PAL.bg1, 0));
        gradient.addColorStop(0.2, rgba(PAL.bg1, 0.38));
        gradient.addColorStop(1, rgba(PAL.bg1, 0.38));
    } else {
        gradient.addColorStop(0, rgba(PAL.bg1, 0.38));
        gradient.addColorStop(0.8, rgba(PAL.bg1, 0.38));
        gradient.addColorStop(1, rgba(PAL.bg1, 0));
    }

    ctx.save();
    ctx.fillStyle = gradient;
    ctx.fillRect(x0, 0, x1 - x0, H);
    ctx.restore();
}

function drawParticles(t) {
    ctx.save();
    for (const particle of particles) {
        const y = ((particle.y - t * particle.speed * (0.4 + ENERGY)) % H + H) % H;
        const x = particle.x + Math.sin(t * 0.3 + particle.phase) * px(20);
        const alpha = particle.side * (0.5 + 0.5 * Math.sin(t * 0.7 + particle.phase));
        ctx.globalAlpha = 0.12 + alpha * 0.18;
        ctx.fillStyle = particle.colour;
        ctx.beginPath();
        ctx.arc(x, y, particle.r, 0, Math.PI * 2);
        ctx.fill();
    }
    ctx.globalAlpha = 1;
    ctx.restore();
}

function drawTextGhost(t) {
    ctx.save();
    ctx.globalAlpha = 0.045;
    paintIcon(ctx, ICON, panelX + panelW * 0.84, px(690) + Math.sin(t * 0.25) * px(14), px(380), PAL.text, px(10));
    ctx.restore();
}

function drawAvatarBlock(t) {
    const alpha = clamp((t - 0.1) / 0.55);
    if (alpha <= 0) return;

    const loudness = levelAt(t);

    // The player renders the character on a transparent canvas: no card, no
    // border, no scrim. The subject stands bottom-right in French and
    // bottom-left in Arabic, on the side opposite the copy.
    const targetWidth = px(620);
    const sourceHeight = Math.max(1, AVH - AVH * AVATAR_CUT_RATIO);
    const dh = targetWidth * (sourceHeight / AVW) * (1 + 0.004 * Math.sin(t * 0.9) + loudness * 0.004);
    const dw = targetWidth;
    const dx = RTL ? px(16) : W - dw - px(20);
    const dy = H - dh + px(6);

    ctx.save();
    ctx.globalAlpha = alpha;

    if (avatar.ready) {
        ctx.drawImage(avatarCanvas, 0, 0, AVW, sourceHeight, dx, dy, dw, dh);
    }

    // Contact shadow under the feet only, so the character sits in the scene
    // without bringing a card back.
    const floorY = Math.min(H - px(6), dy + dh * 0.985);
    const shadow = ctx.createRadialGradient(dx + dw * 0.5, floorY, 0, dx + dw * 0.5, floorY, dw * 0.32);
    shadow.addColorStop(0, 'rgba(0,0,0,0.45)');
    shadow.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = shadow;
    ctx.fillRect(dx + dw * 0.1, floorY - px(26), dw * 0.8, px(52));

    ctx.restore();
}

function drawEqualiser(t, centerX, alpha = 1) {
    if (!envelope) return;

    const count = 30;
    const barW = px(5);
    const gap = px(5);
    const total = count * (barW + gap) - gap;
    const baseY = eqY + px(46);
    let x = centerX - total / 2;

    for (let i = 0; i < count; i++) {
        const sample = levelAt(t - (count - 1 - i) * 0.035);
        const idle = 0.05 + 0.03 * Math.sin(t * 1.7 + i * 0.6);
        const value = Math.pow(Math.max(idle, sample), 0.8);
        const height = px(5) + value * px(40);

        ctx.fillStyle = mix(PAL.primary, PAL.accent, i / (count - 1));
        ctx.globalAlpha = (0.36 + value * 0.5) * alpha;
        roundRectPath(ctx, x, baseY - height, barW, height, barW / 2);
        ctx.fill();

        x += barW + gap;
    }

    ctx.globalAlpha = 1;
}

function drawHeader(t) {
    const enter = clamp((t - 1.15) / 0.5);
    if (enter <= 0) return;

    ctx.save();
    ctx.globalAlpha = enter;
    ctx.drawImage(headerLayer, 0, px(46) - px(18) * (1 - easeOutCubic(enter)));
    ctx.restore();
}

function logoBadgeBox() {
    const badge = px(78);

    return { badge, bx: RTL ? W - M - badge : M, by: px(46) };
}

function paintBrandMark(g, cx, cy, size) {
    if (logoImage) {
        const pad = size * 0.16;
        const box = size - pad * 2;
        const ratio = logoImage.width / logoImage.height || 1;
        const dw = ratio > 1 ? box : box * ratio;
        const dh = ratio > 1 ? box / ratio : box;
        g.drawImage(logoImage, cx - dw / 2, cy - dh / 2, dw, dh);
        return;
    }

    g.font = `800 ${Math.round(size * 0.42)}px ${FONT}`;
    g.fillStyle = PAL.primary;
    g.textAlign = 'center';
    g.textBaseline = 'middle';
    g.fillText(brandInitials, cx, cy + size * 0.02);
}

// Branded opening: the logo plate grows over the offer card, then docks into
// the header badge. Everything is a function of t so frames stay identical.
function drawLogoSting(t) {
    if (t < 0.35 || t > 1.95) return;

    const end = logoBadgeBox();
    const startX = panelX + panelW * 0.5;
    const startY = px(470);
    const startSize = px(220);
    const endX = end.bx + end.badge / 2;
    const endY = end.by + end.badge / 2;

    const fly = easeOutCubic(clamp((t - 1.15) / 0.55));
    const appear = clamp((t - 0.35) / 0.45);
    const alpha = appear * (1 - clamp((t - 1.78) / 0.15));

    if (alpha <= 0) return;

    const x = startX + (endX - startX) * fly;
    const y = startY + (endY - startY) * fly;
    const size = startSize + (end.badge - startSize) * fly;
    const pop = 0.82 + 0.18 * easeOutBack(appear);

    ctx.save();
    ctx.globalAlpha = alpha;

    // glow rings behind the plate
    ctx.strokeStyle = rgba(PAL.accent, 0.55 * (1 - fly * 0.6));
    ctx.lineWidth = px(3);
    ctx.beginPath();
    ctx.arc(x, y, size * 0.66, -Math.PI / 2 + t * 1.7, -Math.PI / 2 + t * 1.7 + Math.PI * 1.3);
    ctx.stroke();

    ctx.strokeStyle = rgba(PAL.primary, 0.35 * (1 - fly));
    ctx.lineWidth = px(1.6);
    ctx.beginPath();
    ctx.arc(x, y, size * 0.78, Math.PI * 0.2 - t * 1.1, Math.PI * 0.2 - t * 1.1 + Math.PI * 0.9);
    ctx.stroke();

    // plate
    const plate = size * pop;
    ctx.shadowColor = rgba(PAL.primary, 0.5);
    ctx.shadowBlur = px(42) * (1 - fly * 0.7);
    roundRectPath(ctx, x - plate / 2, y - plate / 2, plate, plate, plate * 0.27);
    ctx.fillStyle = rgba(PAL.bg1, 0.94);
    ctx.fill();
    ctx.shadowBlur = 0;
    ctx.strokeStyle = rgba(PAL.primary, 0.7);
    ctx.lineWidth = px(2);
    ctx.stroke();

    // light sweep across the plate
    if (fly < 0.4) {
        ctx.save();
        roundRectPath(ctx, x - plate / 2, y - plate / 2, plate, plate, plate * 0.27);
        ctx.clip();
        const band = plate * 0.32;
        const gx = x - plate / 2 - band + plate * 2 * clamp((t - 0.6) / 0.5);
        const gradient = ctx.createLinearGradient(gx, y - plate / 2, gx + band, y + plate / 2);
        gradient.addColorStop(0, rgba('#FFFFFF', 0));
        gradient.addColorStop(0.5, rgba('#FFFFFF', 0.55));
        gradient.addColorStop(1, rgba('#FFFFFF', 0));
        ctx.fillStyle = gradient;
        ctx.fillRect(x - plate / 2, y - plate / 2, plate, plate);
        ctx.restore();
    }

    paintBrandMark(ctx, x, y, plate);
    ctx.restore();
}

// Runs after the header has settled: a slow specular sweep on the badge and
// a gold pulse ring when the subscribe CTA is on screen.
function drawBadgeSheen(t) {
    if (t < 1.8 || !logoImage) return;

    const { badge, bx, by } = logoBadgeBox();
    const cycle = 6.4;
    const sweep = ((t - 2.2) % cycle) / cycle;

    if (sweep < 0.2) {
        const p = sweep / 0.2;
        ctx.save();
        roundRectPath(ctx, bx, by, badge, badge, px(14));
        ctx.clip();
        const band = badge * 0.45;
        const gx = bx - band + (badge + band * 2) * p;
        const gradient = ctx.createLinearGradient(gx, by, gx + band, by + badge);
        gradient.addColorStop(0, rgba('#FFFFFF', 0));
        gradient.addColorStop(0.5, rgba('#FFFFFF', 0.42));
        gradient.addColorStop(1, rgba('#FFFFFF', 0));
        ctx.fillStyle = gradient;
        ctx.fillRect(bx, by, badge, badge);
        ctx.restore();
    }

    if (ctaStart !== null && t >= ctaStart) {
        const u = ((t - ctaStart) % 1.5) / 1.5;
        ctx.save();
        ctx.globalAlpha = (1 - u) * 0.55;
        const grow = px(4) + px(16) * u;
        roundRectPath(ctx, bx - grow, by - grow, badge + grow * 2, badge + grow * 2, px(14) + grow * 0.4);
        ctx.strokeStyle = rgba(PAL.accent, 0.9);
        ctx.lineWidth = px(2);
        ctx.stroke();
        ctx.restore();
    }
}

function drawKickerSlot(t) {
    const enter = clamp((t - 1.45) / 0.5);
    if (enter <= 0) return;

    const y = momentTop + px(18) * (1 - easeOutCubic(enter));
    const moment = currentMoment(t);
    const inP = moment ? clamp((t - moment.start) / 0.25) : 0;
    const outP = moment ? clamp((moment.end - t) / 0.25) : 0;
    const alpha = Math.min(inP, outP);
    const mask = moment
        ? clamp((t - (moment.start - 0.15)) / 0.15) * clamp((moment.end + 0.3 - t) / 0.25)
        : 0;

    // The keyword chip replaces the kicker in the same slot: the kicker
    // clears the slot before the chip arrives, so the two labels never
    // show through each other.
    ctx.save();
    ctx.globalAlpha = enter * (1 - mask);
    ctx.drawImage(kickerLayer, panelX, y);
    ctx.restore();

    if (!moment || alpha <= 0) return;

    const shift = TRANSITION === 'slide' ? px(30) * (1 - easeOutCubic(inP)) : 0;
    const x = RTL ? panelX + shift : panelX - shift;

    ctx.save();
    ctx.globalAlpha = enter * alpha;
    ctx.drawImage(moment.layer, x, y + px(8) * (1 - easeOutCubic(inP)));
    ctx.restore();
}

function drawTitle(t) {
    const enter = clamp((t - 1.2) / 0.6);
    const retreat = ctaStart === null ? 1 : 1 - clamp((t - ctaStart) / 0.35);
    if (enter <= 0 || retreat <= 0 || titleWords.length === 0) return;

    // Kinetic reveal: each word rises and fades on its own beat, so the title
    // builds with the voice instead of wiping in as one block. The title
    // leaves the stage when the end card takes over.
    titleWords.forEach((word, index) => {
        const start = 1.2 + index * 0.055;
        const progress = clamp((t - start) / 0.45);
        if (progress <= 0) return;

        const eased = easeOutCubic(progress);

        const offset = px(16) * (1 - eased);

        ctx.save();
        ctx.globalAlpha = eased * retreat;
        ctx.shadowColor = 'rgba(0,0,0,0.55)';
        ctx.shadowBlur = px(16);
        ctx.shadowOffsetY = px(7);
        ctx.drawImage(word.canvas, word.x, word.y + offset);
        ctx.restore();
    });

    // accent rule under the title, drawn once the first words have landed
    const ruleY = titleTop + titleBlockHeight + px(2);
    const ruleProgress = easeOutCubic(clamp((t - 1.35) / 0.6)) * retreat;
    ctx.save();
    ctx.globalAlpha = ruleProgress;
    const gradient = ctx.createLinearGradient(panelX, 0, panelX + panelW, 0);
    gradient.addColorStop(0, PAL.primary);
    gradient.addColorStop(1, rgba(PAL.accent, 0));
    ctx.fillStyle = gradient;
    if (RTL) {
        ctx.fillRect(panelX + panelW - panelW * ruleProgress * 0.42, ruleY, panelW * 0.42 * ruleProgress, px(3));
    } else {
        ctx.fillRect(panelX, ruleY, panelW * 0.42 * ruleProgress, px(3));
    }
    ctx.restore();
}

function drawFacts(t) {
    const retreat = ctaStart === null ? 1 : 1 - clamp((t - ctaStart) / 0.35);
    if (retreat <= 0) return;

    factLayers.forEach((fact, index) => {
        const enter = clamp((t - 1.5 - index * 0.09) / 0.55) * retreat;
        if (enter <= 0) return;

        ctx.save();
        ctx.globalAlpha = enter;
        ctx.drawImage(fact.canvas, fact.x, fact.y + px(26) * (1 - easeOutCubic(enter)));
        ctx.restore();
    });
}

function drawCta(t) {
    const enter = clamp((t - 1.72) / 0.5);
    if (enter <= 0) return;

    const pulse = 1 + 0.014 * Math.sin(t * 2.4) * ENERGY;
    const w = ctaWidth * pulse;
    const h = ctaH * pulse;
    const x = RTL ? panelX + panelW - w : panelX;
    const y = ctaY + (ctaH - h) / 2;

    ctx.save();
    ctx.globalAlpha = enter;

    ctx.shadowColor = rgba(PAL.primary, 0.45);
    ctx.shadowBlur = px(24);
    ctx.drawImage(ctaLayer, x, y, w, h);
    ctx.shadowBlur = 0;

    ctx.restore();
}

function drawEndCard(t) {
    if (ctaStart === null || t < ctaStart) return;

    // The card is opaque from the first frame and slides over the facts:
    // crossfading two translucent panels reads as a visual glitch.
    const enter = clamp((t - ctaStart) / 0.15);
    const slide = easeOutCubic(clamp((t - ctaStart) / 0.5));
    const y = factsTop - px(18) + px(46) * (1 - slide);

    ctx.save();
    ctx.globalAlpha = enter;
    ctx.drawImage(endCardLayer, panelX, y, panelW, endCardLayer.height);
    ctx.restore();
}

function drawCaption(t) {
    if (captionEntries.length === 0 || t < 1.7) return;

    // The end card already carries the closing CTA: keeping the subtitle on
    // top of the donation block turns the last shot into a pile of text.
    if (ctaStart !== null && t >= ctaStart - 0.1) return;

    let index = -1;
    for (let i = 0; i < captionEntries.length; i++) {
        const entry = captionEntries[i];
        if (t >= Math.max(entry.start, 1.7) - 0.001 && t < entry.end + 0.001) {
            index = i;
            break;
        }
    }

    if (index < 0) return;
    const entry = captionEntries[index];
    const canvas = captionLayer(entry);
    const y = captionBottom - canvas.height;
    const enter = clamp((t - Math.max(entry.start, 1.7)) / 0.2);

    // outgoing chunk fades under the incoming one
    if (index > 0 && enter < 1) {
        const previous = captionEntries[index - 1];
        const old = captionLayer(previous);
        ctx.save();
        ctx.globalAlpha = (1 - enter) * 0.85;
        ctx.drawImage(old, panelX, captionBottom - old.height);
        ctx.restore();
    }

    ctx.save();
    ctx.globalAlpha = enter;

    if (TRANSITION === 'wipe') {
        const width = panelW * easeOutCubic(enter);
        ctx.beginPath();
        if (RTL) {
            ctx.rect(panelX + panelW - width, y, width, canvas.height);
        } else {
            ctx.rect(panelX, y, width, canvas.height);
        }
        ctx.clip();
        ctx.drawImage(canvas, panelX, y);
    } else if (TRANSITION === 'slide') {
        ctx.drawImage(canvas, panelX, y + px(18) * (1 - easeOutCubic(enter)));
    } else {
        ctx.drawImage(canvas, panelX, y);
    }

    ctx.restore();
}

function drawProgress(t) {
    const progress = clamp(t / Math.max(0.1, totalDuration), 0, 1);
    const height = px(7);

    ctx.fillStyle = rgba(PAL.text, 0.08);
    ctx.fillRect(0, H - height, W, height);

    ctx.fillStyle = progressGradient;
    ctx.shadowColor = rgba(PAL.primary, 0.6);
    ctx.shadowBlur = px(18);
    ctx.fillRect(0, H - height, W * progress, height);
    ctx.shadowBlur = 0;
}

function drawIntro(t) {
    const fadeEnd = 1.7;
    const hold = 1.0;
    if (t >= fadeEnd) return;

    const alpha = t < hold ? 1 : 1 - smoothstep((t - hold) / (fadeEnd - hold));
    if (alpha <= 0) return;

    const enter = easeOutCubic(clamp(t / 0.5));
    const cardH = px(330);
    const cardY = px(300) + px(40) * (1 - enter);

    ctx.save();
    ctx.globalAlpha = alpha;

    roundRectPath(ctx, panelX, cardY, panelW, cardH, px(28));
    ctx.fillStyle = rgba(PAL.bg1, 0.9);
    ctx.fill();
    ctx.strokeStyle = rgba(PAL.primary, 0.35);
    ctx.lineWidth = 2;
    ctx.stroke();

    const badge = px(96);
    const bx = RTL ? panelX + panelW - px(56) - badge : panelX + px(56);
    const by = cardY + px(44);

    roundRectPath(ctx, bx, by, badge, badge, px(24));
    ctx.fillStyle = rgba(PAL.primary, 0.16);
    ctx.fill();
    ctx.strokeStyle = rgba(PAL.primary, 0.55);
    ctx.lineWidth = 1.6;
    ctx.stroke();

    if (logoImage) {
        const pad = px(16);
        const box = badge - pad * 2;
        const ratio = logoImage.width / logoImage.height || 1;
        const dw = ratio > 1 ? box : box * ratio;
        const dh = ratio > 1 ? box / ratio : box;
        ctx.drawImage(logoImage, bx + (badge - dw) / 2, by + (badge - dh) / 2, dw, dh);
    } else {
        ctx.font = `800 ${px(34)}px ${FONT}`;
        ctx.fillStyle = PAL.primary;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(brandInitials, bx + badge / 2, by + badge / 2 + px(2));
    }

    const tx = RTL ? bx - px(30) : bx + badge + px(30);

    ctx.save();
    ctx.direction = RTL ? 'rtl' : 'ltr';
    ctx.textAlign = align;
    ctx.textBaseline = 'alphabetic';

    const brandFit = fitLines(ctx, brandName, panelW - px(220), 2, 800, px(44), px(30));
    ctx.font = brandFit.font;
    ctx.fillStyle = PAL.text;
    let y = by + px(34);
    for (const lineText of brandFit.lines) {
        ctx.fillText(lineText, tx, y);
        y += brandFit.size * 1.18;
    }

    ctx.font = `600 ${px(15)}px ${FONT}`;
    ctx.fillStyle = rgba(PAL.primary, 0.95);
    if ('letterSpacing' in ctx) ctx.letterSpacing = px(3) + 'px';
    ctx.fillText(kicker.toUpperCase(), tx, y + px(10));
    if ('letterSpacing' in ctx) ctx.letterSpacing = '0px';

    // The opening card holds the greeting; the offer context fills the empty
    // middle so the first frame already says which job this is.
    const introFacts = [String((data.facts || {}).company || ''), String((data.facts || {}).location || '')]
        .map((value) => value.trim())
        .filter((value) => value !== '')
        .join(' · ');
    const introContext = introFacts !== '' ? introFacts : String(data.title || '').trim();

    if (introContext !== '') {
        const fit = fitLines(ctx, introContext, panelW - px(220), 1, 700, px(26), px(18));
        ctx.font = fit.font;
        ctx.fillStyle = rgba(PAL.text, 0.8);
        ctx.fillText(fit.lines.length > 1 ? fit.lines[0] + '…' : fit.lines[0], tx, cardY + cardH - px(132));
    }

    ctx.restore();

    ctx.save();
    ctx.direction = RTL ? 'rtl' : 'ltr';
    ctx.textAlign = align;
    ctx.font = `700 ${px(40)}px ${FONT}`;
    ctx.fillStyle = PAL.text;
    ctx.fillText(greeting, textX, cardY + cardH - px(74));

    const lineW = px(140) * enter;
    ctx.fillStyle = PAL.accent;
    const lineY = cardY + cardH - px(46);
    if (RTL) {
        ctx.fillRect(panelX + panelW - px(56) - lineW, lineY, lineW, px(3));
    } else {
        ctx.fillRect(panelX + px(56), lineY, lineW, px(3));
    }
    ctx.restore();

    ctx.restore();
}

function drawVignette() {
    ctx.drawImage(vignetteLayer, 0, 0);
}

function drawGrain(t) {
    if (!grainPattern) return;

    const size = grainLayer.width;
    const ox = (Math.floor(t * 7) * 17) % size;
    const oy = (Math.floor(t * 5) * 11) % size;

    ctx.save();
    ctx.globalAlpha = 0.55;
    ctx.translate(-ox, -oy);
    ctx.fillStyle = grainPattern;
    ctx.fillRect(ox, oy, W, H);
    ctx.restore();
}

// ------------------------------------------------------------------ shot list
// A video is a sequence of shots, not one frozen layout: every section gets its
// own camera move and its own set of visible layers, and the cut lands on a
// narration boundary instead of an arbitrary timer.
let SHOTS = [];

function buildShotList() {
    const total = totalDuration;

    if (!(total > 0)) return [];

    const count = total > 26 ? 6 : total > 17 ? 5 : 4;
    const cutTimes = [0];

    for (let i = 1; i < count; i++) {
        const target = (total * i) / count;
        let snapped = target;

        if (Array.isArray(captionEntries) && captionEntries.length > 0) {
            let best = captionEntries[0].start;
            for (const entry of captionEntries) {
                if (Math.abs(entry.start - target) < Math.abs(best - target)) best = entry.start;
            }
            snapped = best;
        }

        cutTimes.push(Math.max(cutTimes[cutTimes.length - 1] + Math.max(2.2, total / (count * 1.6)), snapped));
    }

    cutTimes.push(total);

    const types = ['hero', 'detail', 'proof', 'detail', 'proof', 'cta'];
    SHOTS = [];

    for (let i = 0; i < cutTimes.length - 1; i++) {
        SHOTS.push({
            index: i,
            start: cutTimes[i],
            end: cutTimes[i + 1],
            type: i === cutTimes.length - 2 ? 'cta' : types[i % (types.length - 1)],
            side: i % 2 === 0 ? 1 : -1,
        });
    }

    window.__shots = SHOTS.map((shot) => ({ type: shot.type, start: shot.start, end: shot.end }));

    return SHOTS;
}

function shotAt(t) {
    if (SHOTS.length === 0) return { index: 0, start: 0, end: Math.max(1, totalDuration), type: 'detail', side: 1 };

    for (const shot of SHOTS) {
        if (t < shot.end) return shot;
    }

    return SHOTS[SHOTS.length - 1];
}

// Slow, continuous camera move inside each shot: the cut resets it, so the
// picture breathes instead of sitting still for thirty seconds.
function cameraAt(shot, t) {
    const span = Math.max(0.001, shot.end - shot.start);
    const progress = clamp((t - shot.start) / span);
    const eased = easeInOutCubic(progress);

    switch (shot.type) {
        case 'hero':
            return { zoom: 1 + 0.04 * eased, x: -px(16) * eased * shot.side, y: 0 };
        case 'proof':
            return { zoom: 1.05 - 0.035 * eased, x: px(12) * eased * shot.side, y: px(8) * (1 - eased) };
        case 'cta':
            return { zoom: 1.02 + 0.035 * eased, x: 0, y: -px(10) * eased };
        default:
            return { zoom: 1.015 + 0.025 * eased, x: px(10) * eased * shot.side, y: 0 };
    }
}

// A short light streak across the frame sells the cut without a cheesy slide.
function drawShotCut(shot, t) {
    if (shot.index === 0) return;

    const progress = clamp((t - shot.start) / 0.26);

    if (progress <= 0 || progress >= 1) return;

    ctx.save();
    ctx.globalAlpha = (1 - progress) * 0.4;
    const x = -W * 0.3 + (W * 1.6) * progress;
    const gradient = ctx.createLinearGradient(x - px(180), 0, x + px(180), H);
    gradient.addColorStop(0, rgba(PAL.primary, 0));
    gradient.addColorStop(0.5, rgba(PAL.accent, 0.9));
    gradient.addColorStop(1, rgba(PAL.primary, 0));
    ctx.fillStyle = gradient;
    ctx.beginPath();
    ctx.moveTo(x - px(180), 0);
    ctx.lineTo(x + px(120), 0);
    ctx.lineTo(x + px(300), H);
    ctx.lineTo(x, H);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
}

// Baked 3D object: one sprite sheet, one cell per frame, no WebGL at render
// time. It sits behind the cards so it adds depth without competing with the
// text, and only during the proof shots where the frame has room.
function drawObjectLayer(t, shot) {
    if (!objectSprite || shot.type !== 'proof') return;
    window.__objectDrawn = (window.__objectDrawn || 0) + 1;

    const frames = Math.max(1, Number(data.object.frames) || 48);
    const columns = Math.max(1, Number(data.object.columns) || 8);
    const rows = Math.max(1, Math.ceil(frames / columns));
    const cellW = objectSprite.width / columns;
    const cellH = objectSprite.height / rows;
    const index = Math.floor((t * 24) % frames);
    const sx = (index % columns) * cellW;
    const sy = Math.floor(index / columns) * cellH;
    const size = px(720);
    const cx = panelX + panelW / 2;
    const cy = H * 0.54;
    const bob = Math.sin(t * 1.1) * px(8);

    ctx.save();
    ctx.globalAlpha = 0.22;
    ctx.drawImage(objectSprite, sx, sy, cellW, cellH, cx - size / 2, cy - size / 2 + bob, size, size);
    ctx.restore();
}

function drawScene(t) {
    const shot = shotAt(t);
    const camera = cameraAt(shot, t);

    // Depth pass: the camera push-in moves the world (background, 3D shards,
    // particles, avatar), never the type. Baked text layers (title words,
    // fact cells, CTA, end card, captions) are drawn AFTER the camera
    // transform: upscaling them with camera.zoom (up to +8 %) visibly
    // softened the text — the #1 quality regression on 1080p renders.
    ctx.save();
    ctx.translate(W / 2, H / 2);
    ctx.scale(camera.zoom, camera.zoom);
    ctx.translate(-W / 2 + camera.x, -H / 2 + camera.y);

    drawBackground(t);
    // Depth pass: sector-driven 3D shards, confined to the left column and
    // drawn before every card and line of type. Nothing decorative is ever
    // painted over the text.
    drawAmbient3d(t);
    drawObjectLayer(t, shot);
    drawTextGhost(t);
    drawParticles(t);
    drawStageGlow(t);
    drawCopyScrim();
    drawAvatarBlock(t);
    drawLogoSting(t);
    drawBadgeSheen(t);

    ctx.restore();

    // ---- type layers: pixel-perfect, outside the camera transform -------
    // Hero shots keep the type alone: revealing the detail cards costs the
    // frame its focus, so they wait for the next shot.
    if (shot.type !== 'hero') {
        drawKickerSlot(t);
        drawFacts(t);
    }

    drawTitle(t);
    drawEndCard(t);
    drawCta(t);
    drawCaption(t);

    // The header is a HUD: it must not be cropped by the camera push-in.
    drawHeader(t);
    drawShotCut(shot, t);
    drawGrain(t);
    drawProgress(t);
    drawIntro(t);
    drawVignette();
}

// ------------------------------------------------------------------- capture
function setStatus(text) {
    statusEl.textContent = text;
    console.log('[render] ' + text);
}

function reportError(message) {
    setStatus(message);
    if (typeof window.__renderError === 'function') {
        window.__renderError(String(message));
    }
}

function toBase64(buffer) {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) {
        binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
    }
    return btoa(binary);
}

function frameBlob() {
    return new Promise((resolve, reject) => {
        try {
            // 0.96: the intermediate JPEG feeds the H.264 encode — at 0.92
            // the double compression (canvas JPEG -> mjpeg pipe -> x264)
            // left visible blocking on the dark gradients.
            if (stage.toBlob) {
                stage.toBlob((blob) => {
                    if (blob) resolve(blob);
                    else reject(new Error('toBlob returned nothing'));
                }, 'image/jpeg', 0.96);
                return;
            }
            const url = stage.toDataURL('image/jpeg', 0.96);
            resolve({ arrayBuffer: async () => {
                const raw = atob(url.slice(url.indexOf(',') + 1));
                const out = new Uint8Array(raw.length);
                for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
                return out.buffer;
            } });
        } catch (err) {
            reject(err);
        }
    });
}

let building = null;

async function build() {
    if (building) return building;
    building = (async () => {
        await document.fonts.ready.catch(() => {});

        if (data.brand && data.brand.logo) {
            await new Promise((resolve) => {
                const image = new Image();
                const timer = setTimeout(resolve, 1500);
                image.onload = () => { logoImage = image; clearTimeout(timer); resolve(); };
                image.onerror = () => { clearTimeout(timer); resolve(); };
                image.src = data.brand.logo;
            });
        }

        if (DONATION && DONATION.qr_url) {
            donationQr = await loadImageUrl(DONATION.qr_url, 3000);
            window.__donationQr = Boolean(donationQr);
        }

        applyBrandPalette();

        if (data.texture && data.texture.url) {
            textureImage = await loadImageUrl(data.texture.url, 3000);
            window.__texture = Boolean(textureImage);
        }

        if (data.object && data.object.url) {
            objectSprite = await loadImageUrl(data.object.url, 6000);
            window.__object = Boolean(objectSprite);
        }

        await avatar.loaded;

        envelope = await loadEnvelope(data.audio_url);
        totalDuration = envelope.duration + OUTRO;

        const chunks = buildCaptionChunks(data.sections, data.text);
        const timeline = buildCaptionTimeline(chunks, envelope.levels, envelope.hop, envelope.duration);
        captionEntries = timeline.entries;
        captionLayers = new Map();

        const ctaPattern = /(abonn|partage|like|اشترك|شارك|أعجبني)/iu;
        ctaStart = null;
        for (const entry of captionEntries) {
            if (ctaPattern.test(entry.text)) {
                ctaStart = Math.max(0, entry.start - 0.2);
                break;
            }
        }
        if (ctaStart === null && totalDuration > 12) {
            ctaStart = Math.max(0, totalDuration - Math.min(6, totalDuration * 0.18));
        }

        buildShotList();

        buildBackground();
        buildPattern();
        // Bloom from a deeper tone: a bright logo colour used full strength in a
        // large radial washes the dark stage into grey.
        glowPrimary = makeGlow(mixHex(PAL.primary, '#05070D', 0.28));
        glowAccent = makeGlow(mixHex(PAL.accent, '#05070D', 0.18));
        buildParticles();
        buildStatics();
        scene3d = createScene3d({
            width: W,
            height: H,
            palette: PAL,
            energy: ENERGY,
            mood: MOOD,
            sector: String((plan.assets && plan.assets.sector) || ICON),
            seed: JOB_SEED,
        });
        buildMoments(captionEntries);
        for (const entry of captionEntries) captionLayer(entry);
        scheduleBlinks();
        scheduleNods();
    })();

    return building;
}

let started = false;

async function startRender() {
    if (started) return;
    started = true;
    startBtn.textContent = 'Rendering…';

    if (avatar.error) {
        reportError('avatar unavailable: ' + avatar.error);
        return;
    }

    if (typeof window.__onFrame !== 'function') {
        reportError('frame sink unavailable');
        return;
    }

    try {
        setStatus('preparing scene…');
        await build();

        const totalFrames = Math.max(1, Math.ceil(totalDuration * FPS));
        setStatus('rendering ' + totalFrames + ' frames at ' + FPS + ' fps…');

        // Lip-sync telemetry: a coarse trace of the mouth command next to the
        // real audio level. RenderQa compares the two to prove the rig is
        // actually driven by the narration, not by the frame clock.
        const lipsync = [];

        for (let index = 0; index < totalFrames; index++) {
            const t = index / FPS;

            avatarFrame(t, 1 / FPS);
            drawScene(t);

            if (index % 5 === 0) {
                lipsync.push({
                    t: Number(t.toFixed(3)),
                    mouth: Number(act.mouth.toFixed(4)),
                    level: Number(levelAt(t).toFixed(4)),
                    vowel: Number((act.articulate ?? 0).toFixed(4)),
                });
            }

            const blob = await frameBlob();
            const buffer = await blob.arrayBuffer();
            await window.__onFrame(toBase64(buffer), index);

            if (index % 120 === 0) {
                console.log('[render] frame ' + index + '/' + totalFrames
                    + ' t=' + t.toFixed(1) + 's');
            }
        }

        setStatus('done');
        if (typeof window.__renderDone === 'function') {
            window.__renderDone({
                duration: envelope.duration,
                total_duration: totalDuration,
                fps: FPS,
                frames: totalFrames,
                art_direction: ART_KEY,
                cta_start: ctaStart,
                shots: SHOTS.map((shot) => ({ type: shot.type, start: shot.start, end: shot.end })),
                speech_start: captionEntries.length > 0 ? captionEntries[0].start : 0,
                speech_end: captionEntries.length > 0 ? captionEntries[captionEntries.length - 1].end : envelope.duration,
                lipsync,
            });
        }
    } catch (err) {
        reportError(err && err.message ? err.message : String(err));
    }
}

window.startRender = startRender;
startBtn.addEventListener('click', startRender);

// Visual QA hook: draws the requested timestamps and returns them as JPEG
// data URLs. The capture loop never calls it.
window.renderPreview = async (times) => {
    await build();
    const frames = [];

    for (const value of times) {
        const t = Math.max(0, Number(value) || 0);
        console.log('[preview] t=' + t.toFixed(2) + ' dur=' + totalDuration.toFixed(2)
            + ' cta=' + String(ctaStart) + ' avatar=' + avatar.ready + ' frameX=' + frameX
            + ' header=' + (headerLayer ? headerLayer.width + 'x' + headerLayer.height : 'null'));
        // Warm the performance state so the preview shows the real pose
        // instead of a single 16 ms step from the neutral face.
        for (let warm = 60; warm >= 1; warm--) avatarFrame(t - warm / FPS, 1 / FPS);
        avatarFrame(t, 1 / FPS);
        drawScene(t);
        frames.push(stage.toDataURL('image/jpeg', 0.9));
    }

    return frames;
};

// ------------------------------------------------------------------ bootstrap
avatar.loaded = new Promise((resolve, reject) => {
    try {
        player = new Player(avatarCanvas, {
            autoplay: false,
            idle: false,
            followPointer: false,
            renderWhenHidden: true,
            maxPixelRatio: 1,
            lang: RTL ? 'ar' : 'fr',
        });

        pose = {
            params: { ...player.params },
            move: { x: 0, y: 0, s: 1 },
            expr: {},
            view: { x: 0, y: 0, zoom: 1, head: false },
        };

        player.load(data.avatar.load_url)
            .then(() => {
                poseBase = { ...player.params };
                pose.params = poseBase;
                avatar.ready = true;
                setStatus('avatar ready');
                resolve();
            })
            .catch((err) => {
                avatar.error = err && err.message ? err.message : String(err);
                setStatus('avatar load failed: ' + avatar.error);
                reject(err instanceof Error ? err : new Error(avatar.error));
            });
    } catch (err) {
        avatar.error = err && err.message ? err.message : String(err);
        setStatus('player init failed: ' + avatar.error);
        reject(err instanceof Error ? err : new Error(avatar.error));
    }
});

avatar.loaded.catch(() => {});




