/**
 * Livliv scene renderer.
 *
 * Usage:
 *   node render.mjs --url <signed scene URL> --out <file.mp4> \
 *                   --audio <narration.wav> \
 *                   --width 1280 --height 720 --fps 30 --timeout 2400
 *
 * The page pushes one JPEG per timeline frame through an exposed function.
 * Frames are piped straight into ffmpeg (image2pipe), which encodes H.264
 * and muxes the narration WAV. Capture runs on the real GPU: with software
 * GL (swiftshader) any canvas readback costs ~500 ms per frame.
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import puppeteer from 'puppeteer';
import ffmpegPath from 'ffmpeg-static';

function parseArgs(argv) {
    const args = {};

    for (let i = 0; i < argv.length; i++) {
        const token = argv[i];
        if (!token.startsWith('--')) continue;
        const key = token.slice(2);
        const value = argv[i + 1];
        args[key] = value;
        i++;
    }

    return args;
}

function writeFrame(stream, buffer) {
    return new Promise((resolve, reject) => {
        if (stream.write(buffer)) {
            resolve();
            return;
        }

        // Long renders hit thousands of back-pressure waits; remove the
        // listeners once drained or the socket warning fires mid-encode.
        const cleanup = () => {
            stream.removeListener('drain', onDrain);
            stream.removeListener('error', onError);
        };
        const onDrain = () => { cleanup(); resolve(); };
        const onError = (error) => { cleanup(); reject(error); };

        stream.once('drain', onDrain);
        stream.once('error', onError);
    });
}

const args = parseArgs(process.argv.slice(2));
const url = args.url;
const out = args.out;
const width = Number(args.width || 1920);
const height = Number(args.height || 1080);
const fps = Number(args.fps || 60);
const crf = Number(args.crf || 16);
const preset = String(args.preset || 'medium');
const audioBitrate = String(args['audio-bitrate'] || '192k');
const timeoutSeconds = Number(args.timeout || 2400);
const audioPath = args.audio || '';

if (!url || !out) {
    console.error('RESULT ' + JSON.stringify({ ok: false, error: 'missing --url or --out' }));
    process.exit(2);
}

if (audioPath && !fs.existsSync(audioPath)) {
    console.error('RESULT ' + JSON.stringify({ ok: false, error: 'audio file not found: ' + audioPath }));
    process.exit(4);
}

if (!ffmpegPath) {
    console.error('RESULT ' + JSON.stringify({ ok: false, error: 'ffmpeg-static binary not found' }));
    process.exit(3);
}

fs.mkdirSync(path.dirname(out), { recursive: true });

let browser = null;
let ffmpeg = null;

try {
    browser = await puppeteer.launch({
        headless: true,
        protocolTimeout: timeoutSeconds * 1000,
        ignoreDefaultArgs: ['--disable-gpu'],
        args: [
            '--no-sandbox',
            '--disable-setuid-sandbox',
            '--disable-dev-shm-usage',
            '--enable-gpu',
            '--ignore-gpu-blocklist',
            '--disable-background-timer-throttling',
            '--disable-backgrounding-occluded-windows',
            '--disable-renderer-backgrounding',
            '--hide-scrollbars',
            '--force-device-scale-factor=1',
        ],
    });

    const ffmpegArgs = [
        '-y',
        '-f', 'image2pipe',
        '-vcodec', 'mjpeg',
        '-framerate', String(fps),
        '-i', '-',
    ];

    if (audioPath) {
        ffmpegArgs.push('-i', audioPath, '-map', '0:v:0', '-map', '1:a:0');
    }

    ffmpegArgs.push(
        '-c:v', 'libx264',
        '-preset', preset,
        '-crf', String(crf),
        '-pix_fmt', 'yuv420p',
        '-profile:v', 'high',
    );

    if (audioPath) {
        ffmpegArgs.push('-c:a', 'aac', '-b:a', audioBitrate);
    }

    ffmpegArgs.push('-movflags', '+faststart', out);

    ffmpeg = spawn(ffmpegPath, ffmpegArgs, { stdio: ['pipe', 'ignore', 'pipe'] });
    let ffmpegError = '';
    ffmpeg.stderr.on('data', (data) => { ffmpegError += data.toString(); });
    const ffmpegDone = new Promise((resolve, reject) => {
        ffmpeg.on('error', reject);
        ffmpeg.on('close', (code) => {
            if (code === 0) resolve();
            else reject(new Error('ffmpeg exited with ' + code + ': ' + ffmpegError.slice(-1200)));
        });
    });
    ffmpegDone.catch(() => { /* surfaced by the await below */ });

    const page = await browser.newPage();
    await page.setViewport({ width, height, deviceScaleFactor: 1 });

    page.on('console', (message) => console.error('[page] ' + message.text()));
    page.on('pageerror', (error) => console.error('[pageerror] ' + error.message));
    page.on('requestfailed', (request) => console.error('[requestfailed] ' + request.url() + ' ' + (request.failure()?.errorText || '')));
    page.on('response', (response) => {
        if (response.status() >= 400) {
            console.error('[http ' + response.status() + '] ' + response.url());
        }
    });

    let resolveDone;
    let rejectDone;
    const done = new Promise((resolve, reject) => {
        resolveDone = resolve;
        rejectDone = reject;
    });

    let lastFrame = null;
    let expectedIndex = 0;
    let framesWritten = 0;

    await page.exposeFunction('__onFrame', async (base64, index) => {
        const buffer = Buffer.from(base64, 'base64');

        // A slow capture loop can skip timeline indices; repeat the previous
        // frame so MP4 timing stays locked to the narration.
        while (expectedIndex < index && lastFrame !== null) {
            await writeFrame(ffmpeg.stdin, lastFrame);
            expectedIndex++;
            framesWritten++;
        }

        await writeFrame(ffmpeg.stdin, buffer);
        lastFrame = buffer;
        expectedIndex = Math.max(expectedIndex, index) + 1;
        framesWritten++;
    });

    await page.exposeFunction('__renderDone', (info) => resolveDone(info || {}));
    await page.exposeFunction('__renderError', (message) => rejectDone(new Error(String(message))));

    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 120000 });
    await page.waitForFunction('typeof window.startRender === "function"', { timeout: 90000 });
    await page.click('#start');

    const timeout = new Promise((_, reject) => {
        setTimeout(() => reject(new Error(`render timeout after ${timeoutSeconds}s`)), timeoutSeconds * 1000);
    });

    const info = await Promise.race([done, timeout]);

    if (lastFrame === null) {
        throw new Error('capture produced no frames');
    }

    const totalFrames = Math.max(Number(info.frames) || 0, expectedIndex);

    while (expectedIndex < totalFrames) {
        await writeFrame(ffmpeg.stdin, lastFrame);
        expectedIndex++;
        framesWritten++;
    }

    ffmpeg.stdin.end();
    await ffmpegDone;

    // Chrome with hardware GPU sometimes never resolves close() on Windows;
    // the encode is already finished, so bound the wait and move on.
    if (browser) {
        await Promise.race([
            browser.close().catch(() => {}),
            new Promise((resolve) => setTimeout(resolve, 5000)),
        ]);
        browser = null;
    }

    if (!fs.existsSync(out) || fs.statSync(out).size < 10000) {
        throw new Error('ffmpeg produced no usable MP4');
    }

    const bytes = fs.statSync(out).size;

    // The lip-sync trace is large and diagnostic only: keep it out of the
    // RESULT line and the timeline sidecar, write it next to the video.
    const { lipsync, ...summary } = info;

    // Sidecar timeline: the scene knows where its own beats are (CTA, speech
    // window). The sound design in L3 reads this instead of guessing.
    try {
        const sidecar = out.replace(/\.mp4$/i, '') + '.timeline.json';
        fs.writeFileSync(sidecar, JSON.stringify({ ...summary, path: out, bytes }, null, 2));
    } catch (e) { /* the timeline is a bonus, never a reason to fail */ }

    if (Array.isArray(lipsync) && lipsync.length > 0) {
        try {
            const trace = out.replace(/\.mp4$/i, '') + '.lipsync.json';
            fs.writeFileSync(trace, JSON.stringify(lipsync));
        } catch (e) { /* diagnostic only */ }
    }

    console.log('RESULT ' + JSON.stringify({
        ok: true,
        path: out,
        bytes,
        capture: { ...summary, frames: totalFrames, written: framesWritten },
    }));
    process.exit(0);
} catch (error) {
    if (browser) {
        try { await browser.close(); } catch (e) { /* browser already gone */ }
    }
    if (ffmpeg && !ffmpeg.killed) {
        try { ffmpeg.kill(); } catch (e) { /* already exited */ }
    }
    console.error('RESULT ' + JSON.stringify({ ok: false, error: error.message }));
    process.exit(1);
}
