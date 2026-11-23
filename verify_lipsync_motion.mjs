/**
 * Non-regression gate: the avatar must articulate, not vibrate.
 *
 * Loads the EXACT shipped driver (public/assets/lipsync.js) through a data URL
 * so the test cannot drift from render.js, then drives it with the real FR and
 * AR narration WAVs produced by the pipeline.
 *
 * Run: node verify_lipsync_motion.mjs
 */

import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(fileURLToPath(import.meta.url));
const shipped = readFileSync(path.join(root, 'public/assets/lipsync.js'), 'utf8');
const {
    extractEnvelope, levelAt, brightAt, speechLevel, createLipSync, RIG,
} = await import('data:text/javascript;base64,' + Buffer.from(shipped).toString('base64'));

let checks = 0;
let failures = 0;

function check(ok, label, detail = '') {
    checks++;
    if (!ok) failures++;
    console.log(`${ok ? 'PASS' : 'FAIL'} : ${label}${detail ? ' — ' + detail : ''}`);
}

/** Minimal PCM WAV reader (the TTS outputs 16-bit mono). */
function readWav(file) {
    const buf = readFileSync(file);
    if (buf.toString('ascii', 0, 4) !== 'RIFF' || buf.toString('ascii', 8, 12) !== 'WAVE') {
        throw new Error(`WAV invalide : ${file}`);
    }

    let offset = 12;
    let fmt = null;
    let data = null;

    while (offset + 8 <= buf.length) {
        const id = buf.toString('ascii', offset, offset + 4);
        const size = buf.readUInt32LE(offset + 4);
        const body = offset + 8;

        if (id === 'fmt ' && size >= 16) {
            fmt = {
                channels: buf.readUInt16LE(body + 2),
                sr: buf.readUInt32LE(body + 4),
                bits: buf.readUInt16LE(body + 14),
            };
        }
        if (id === 'data') data = { body, size };
        offset = body + size + (size % 2);
    }

    if (!fmt || !data || fmt.bits !== 16) throw new Error(`WAV PCM 16 bits attendu : ${file}`);
    const count = Math.floor(data.size / (fmt.channels * 2));
    const samples = new Float32Array(count);
    for (let i = 0; i < count; i++) {
        samples[i] = buf.readInt16LE(data.body + i * fmt.channels * 2) / 32768;
    }
    return { samples, sr: fmt.sr };
}

function drive(wav, fps) {
    const env = extractEnvelope(wav.samples, wav.sr);
    const lips = createLipSync();
    const frames = Math.max(1, Math.ceil(env.duration * fps));
    const trace = [];

    for (let i = 0; i < frames; i++) {
        const t = i / fps;
        const look = t + 0.02;
        const out = lips.step(1 / fps, levelAt(env, t), speechLevel(env, look), brightAt(env, look));
        trace.push({ t, level: levelAt(env, t), ...out });
    }
    return { env, trace };
}

/** Old jaw driver, kept only to MEASURE the stuck-half-open frame it caused. */
function oldMaxMouth(env, fps) {
    const frames = Math.max(1, Math.ceil(env.duration * fps));
    let live = 0;
    let mouth = 0;
    let max = 0;

    for (let i = 0; i < frames; i++) {
        const raw = levelAt(env, i / fps + 0.02);
        live += (raw - live) * Math.min(1, (1 / fps) * 26);
        const gate = Math.max(0, Math.min(1, (live - 0.05) / 0.16));
        const speech = gate * gate * (3 - 2 * gate);
        const target = speech * (0.1 + 0.24 * Math.pow(Math.max(0, Math.min(1, live)), 0.7));
        const rate = target > mouth ? (1 / fps) * 30 : (1 / fps) * 12;
        mouth += (target - mouth) * Math.min(1, rate);
        max = Math.max(max, mouth);
    }
    return max;
}

/** Old driver, kept only to MEASURE the regression it caused. */
function oldVowelSignFlips(env, fps) {
    const frames = Math.max(1, Math.ceil(env.duration * fps));
    let prev = 0;
    let loudPrev = 0;
    let live = 0;
    let flips = 0;

    for (let i = 0; i < frames; i++) {
        const raw = levelAt(env, i / fps + 0.02);
        live += (raw - live) * Math.min(1, (1 / fps) * 26);
        const articulate = Math.max(-0.22, Math.min(0.22, (live - loudPrev) * 6));
        loudPrev += (live - loudPrev) * 0.35;
        const sign = articulate > 0.05 ? 1 : articulate < -0.05 ? -1 : 0;
        if (sign !== 0 && prev !== 0 && sign !== prev) flips++;
        if (sign !== 0) prev = sign;
    }
    return flips;
}

function crossings(values, threshold) {
    let count = 0;
    let above = values[0] > threshold;
    for (let i = 1; i < values.length; i++) {
        const now = values[i] > threshold;
        if (now !== above) count++;
        above = now;
    }
    return count;
}

const files = [
    { lang: 'AR', file: path.join(root, 'storage/app/public/audio/narration_job_9_20261122_211318_qrek.wav') },
    { lang: 'FR', file: path.join(root, 'storage/app/public/audio/narration_job_10_20261122_212251_aan3.wav') },
];

for (const { lang, file } of files) {
    let wav;
    try {
        wav = readWav(file);
    } catch (err) {
        check(false, `${lang} WAV réel lisible`, err.message);
        continue;
    }

    const { env, trace } = drive(wav, 60);
    const duration = env.duration;
    const mouth = trace.map((row) => row.mouthOpen);
    const maxMouth = Math.max(...mouth);
    const minMouth = Math.min(...mouth);
    const quiet = trace.filter((row) => row.level <= 0.05).map((row) => row.mouthOpen);
    const maxQuiet = quiet.length ? Math.max(...quiet) : 0;
    const shapes = new Set(trace.map((row) => row.shape).filter(Boolean));
    // Every change of the committed viseme counts: '' -> wide, wide -> '',
    // '' -> round, etc. A direct wide -> round flip would count too.
    const commits = trace.reduce((n, row, i) => (
        i > 0 && row.shape !== trace[i - 1].shape ? n + 1 : n
    ), 0);
    const oldFlips = oldVowelSignFlips(env, 60);
    const oldMax = oldMaxMouth(env, 60);
    const newCrossings = crossings(mouth, RIG.halfAbove);

    check(env.levels.length >= 20, `${lang} enveloppe réelle extraite`, `${env.levels.length} points`);
    check(maxMouth > RIG.openAbove, `${lang} mâchoire atteint le visème "open"`, `max ${maxMouth.toFixed(3)} > ${RIG.openAbove}`);
    check(minMouth < RIG.closedBelow, `${lang} mâchoire revient au visème "closed"`, `min ${minMouth.toFixed(3)} < ${RIG.closedBelow}`);
    check(maxQuiet <= 0.35, `${lang} bouche fermée au silence (gate RenderQa)`, `max silence ${maxQuiet.toFixed(3)}`);
    check(shapes.has('round') && shapes.has('wide'), `${lang} visèmes round ET wide atteints`, [...shapes].join('+') || 'aucun');
    check(commits / duration <= 8, `${lang} pas de vibration des formes de bouche`, `${(commits / duration).toFixed(2)} commits/s`);
    check(newCrossings / duration <= 12, `${lang} mâchoire au rythme des syllabes`, `${(newCrossings / duration).toFixed(2)} changements/s`);
    check(oldMax <= RIG.openAbove && maxMouth > RIG.openAbove, `${lang} ancien pilote bloqué en "half", nouveau pilote articule`, `ancien max ${oldMax.toFixed(3)}, nouveau ${maxMouth.toFixed(3)}`);
    check(commits / duration < oldFlips / duration, `${lang} pilote actuel plus stable que l'ancien dérivé`, `${(commits / duration).toFixed(2)} vs ${(oldFlips / duration).toFixed(2)}/s`);

    // Frame-rate independence: 60 fps (render) and 120 fps must agree.
    const fine = drive(wav, 120).trace;
    let maxDelta = 0;
    let vowelAgree = 0;
    let sampled = 0;
    for (const row of trace) {
        const idx = Math.min(fine.length - 1, Math.round(row.t * 120));
        maxDelta = Math.max(maxDelta, Math.abs(row.mouthOpen - fine[idx].mouthOpen));
        if (row.vowel === fine[idx].vowel) vowelAgree++;
        sampled++;
    }
    check(maxDelta < 0.12, `${lang} indépendant du framerate (mâchoire)`, `écart max ${maxDelta.toFixed(3)}`);
    check(vowelAgree / sampled >= 0.9, `${lang} indépendant du framerate (visèmes)`, `${(100 * vowelAgree / sampled).toFixed(1)} % identiques`);
}

console.log(`\n${failures === 0 ? 'PASS' : 'ECHEC'} lip-sync : ${checks - failures}/${checks} contrôles réels (WAV FR + AR, pilote livré).`);
process.exit(failures === 0 ? 0 : 1);
