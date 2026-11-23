/**
 * Lip-sync driver for the Livliv rig. Pure JS: no DOM, no player import.
 *
 * render.js and verify_lipsync_motion.mjs load THIS SAME file, so the
 * regression test measures the exact code that draws the videos.
 *
 * Livliv's mouth contract (dist/chunks/params-*.js, runtime/puppet.d.ts):
 *   mouthOpen 0..1 : closed < 0.08, half ~0.16..0.46, open > 0.54
 *                    (+-0.04 hysteresis), 55 ms minimum hold between frames
 *   vowel    -1..1 : round < -0.65, wide > +0.65, exit at -0.35 / +0.35
 *
 * The previous driver used the DERIVATIVE of the loudness envelope as the
 * vowel. Real speech rises and falls on every syllable (5-10 Hz), so that
 * signal changed sign several times a second and the rig switched
 * round <-> wide on each flip: the mouth vibrated instead of articulating.
 * mouthOpen also stayed inside 0.1..0.34, i.e. always the same half-open
 * drawing, jittering across the closed threshold.
 *
 * This driver instead:
 *   - opens fast / closes slowly at syllable rate (one clean beat per syllable),
 *   - slams shut on true silence,
 *   - commits a round/wide viseme from the real F1/F2 band balance, held long
 *     enough to be seen, with hysteresis so noise cannot flip it.
 */

export const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));

/** Seuils réels du player Livliv, utilisés aussi par le test de non-régression. */
export const RIG = Object.freeze({
    closedBelow: 0.08,
    halfAbove: 0.16,
    openAbove: 0.54,
    roundBelow: -0.65,
    wideAbove: 0.65,
    minFrameHold: 0.055,
});

/**
 * Band-split loudness + vowel-colour envelope from decoded PCM samples.
 * Ported verbatim from render.js so the test and the renderer agree.
 *
 * @param {Float32Array} samples mono PCM, -1..1
 * @param {number} sr sample rate in Hz
 * @returns {{levels:number[], bright:number[], floor:number, ceil:number,
 *            hop:number, duration:number}}
 */
export function extractEnvelope(samples, sr) {
    const hop = Math.max(1, Math.round(sr * 0.02));
    const levels = [];
    const bright = [];
    let peak = 0;

    // Two one-pole band splits: 300-1200 Hz ~ F1 (openness),
    // 1500-3500 Hz ~ F2 (frontness). Their balance is the vowel colour.
    const coeff = (freq) => 1 - Math.exp((-2 * Math.PI * freq) / sr);
    const a300 = coeff(300);
    const a1200 = coeff(1200);
    const a1500 = coeff(1500);
    const a3500 = coeff(3500);
    let s300 = 0;
    let s1200 = 0;
    let s1500 = 0;
    let s3500 = 0;

    for (let start = 0; start < samples.length; start += hop) {
        const end = Math.min(samples.length, start + hop);
        let sum = 0;
        let lowSum = 0;
        let highSum = 0;

        for (let i = start; i < end; i++) {
            const x = samples[i];
            s300 += a300 * (x - s300);
            s1200 += a1200 * (x - s1200);
            s1500 += a1500 * (x - s1500);
            s3500 += a3500 * (x - s3500);
            const low = s1200 - s300;
            const high = s3500 - s1500;
            sum += x * x;
            lowSum += low * low;
            highSum += high * high;
        }

        const rms = Math.sqrt(sum / Math.max(1, end - start));
        const lowRms = Math.sqrt(lowSum / Math.max(1, end - start));
        const highRms = Math.sqrt(highSum / Math.max(1, end - start));
        levels.push(rms);
        bright.push(highRms / (lowRms + highRms + 1e-9));
        if (rms > peak) peak = rms;
    }

    const normalised = peak > 0
        ? levels.map((value) => Math.min(1, Math.pow(value / peak, 0.7)))
        : levels.slice();

    // Calibrate on this narration: FR and AR voices have very different
    // absolute levels, so fixed thresholds cannot drive a full open/close.
    const voiced = normalised.filter((value) => value > 0.06).sort((a, b) => a - b);
    const percentile = (sorted, q, fallback) => sorted.length
        ? sorted[Math.min(sorted.length - 1, Math.max(0, Math.round((sorted.length - 1) * q)))]
        : fallback;
    const floor = percentile(voiced, 0.15, 0.05);
    const ceilRaw = percentile(voiced, 0.90, 0.55);

    const voicedBright = bright
        .filter((_, index) => normalised[index] > 0.06)
        .sort((a, b) => a - b);
    const brightFloor = percentile(voicedBright, 0.15, 0.15);
    const brightCeil = percentile(voicedBright, 0.85, 0.45);
    const brightSpan = Math.max(0.05, brightCeil - brightFloor);
    const shapedBright = bright.map((value) => clamp((value - brightFloor) / brightSpan, 0, 1));

    return {
        levels: normalised,
        bright: shapedBright,
        floor,
        ceil: Math.max(floor + 0.08, ceilRaw),
        hop: hop / sr,
        duration: samples.length / sr,
    };
}

/**
 * Linear interpolation between 20 ms hops. Without it the driver receives a
 * stair-step signal and the jaw visibly ticks on each hop boundary.
 */
function interpolate(values, envelope, t) {
    if (!envelope || t < 0 || t > envelope.duration || values.length === 0) return 0;
    const position = t / envelope.hop;
    const index = clamp(Math.floor(position), 0, values.length - 1);
    const next = Math.min(values.length - 1, index + 1);
    const a = values[index] ?? 0;
    const b = values[next] ?? a;
    return a + (b - a) * clamp(position - index, 0, 1);
}

/** Interpolated level -> 0..1 on this narration's own floor..ceil. */
export function speechLevel(envelope, t) {
    const raw = interpolate(envelope?.levels ?? [], envelope, t);
    return clamp((raw - (envelope?.floor ?? 0)) / Math.max(0.08, (envelope?.ceil ?? 1) - (envelope?.floor ?? 0)), 0, 1);
}

/**
 * Raw normalised level at t (telemetry / RenderQa gate / silence detection).
 * Kept on the 20 ms hop grid on purpose: the QA gate measures this exact
 * stair-step, and an interpolated ramp at a silence boundary could otherwise
 * open the jaw on a frame the gate calls quiet.
 */
export function levelAt(envelope, t) {
    if (!envelope || t < 0 || t > envelope.duration) return 0;
    const index = clamp(Math.round(t / envelope.hop), 0, envelope.levels.length - 1);
    return envelope.levels[index] || 0;
}

/** Shaped F2/F1 balance at t. */
export function brightAt(envelope, t) {
    const value = interpolate(envelope?.bright ?? [], envelope, t);
    return envelope?.bright?.length ? value : 0.5;
}

/**
 * Stateful frame driver. Feed it one frame at a time, in timeline order.
 *
 * @returns {{mouthOpen:number, vowel:number, silent:boolean, shape:string}}
 */
export function createLipSync() {
    let jaw = 0;       // internal 0..1 mouth drive
    let tone = 0.5;    // smoothed vowel colour
    let shape = '';    // '' | 'round' | 'wide' (committed viseme)
    let shapeAge = 10; // seconds since last commit

    const VISEME_HOLD = 0.12; // a shape is shown at least 120 ms (> rig's 55 ms)

    function step(dt, level, speech, brightness) {
        const d = clamp(dt, 1e-4, 0.25);
        const silent = level <= 0.05;

        // Jaw: 30 ms attack, 110 ms release. One clean open per syllable
        // instead of a 20 ms chatter. On true silence it shuts at once: a
        // talking head must not hold a half-open mouth over a pause, and the
        // RenderQa gate checks exactly that (mouth <= 0.35 when level <= 0.05).
        if (silent) {
            jaw = 0;
        } else {
            const target = clamp(speech, 0, 1);
            const tau = target > jaw ? 0.030 : 0.110;
            jaw += (target - jaw) * (1 - Math.exp(-d / tau));
        }

        // Vowel colour: smooth at vowel rate (90 ms), then COMMIT a shape with
        // hysteresis. Never feed the raw derivative to the rig.
        tone += (clamp(brightness, 0, 1) - tone) * (1 - Math.exp(-d / 0.090));
        shapeAge += d;

        if (shapeAge >= VISEME_HOLD) {
            if (shape === '') {
                if (tone > 0.72) { shape = 'wide'; shapeAge = 0; }
                else if (tone < 0.28) { shape = 'round'; shapeAge = 0; }
            } else if (shape === 'wide') {
                if (tone < 0.54) { shape = ''; shapeAge = 0; }
            } else if (tone > 0.46) {
                shape = '';
                shapeAge = 0;
            }
        }

        return {
            // 0.06..0.78 spans all three rig frames: closed, half and open.
            mouthOpen: clamp(0.06 + 0.72 * jaw, 0, 1),
            // 0.78 / -0.78 cross the rig's +/-0.65 viseme thresholds.
            vowel: shape === 'wide' ? 0.78 : shape === 'round' ? -0.78 : 0,
            silent,
            shape,
        };
    }

    function reset() {
        jaw = 0;
        tone = 0.5;
        shape = '';
        shapeAge = 10;
    }

    return { step, reset, get state() { return { jaw, tone, shape, shapeAge }; } };
}
