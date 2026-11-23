// Bakes a downloaded GLTF into a horizontal sprite sheet with alpha, so the
// renderer can draw a 3D object without any WebGL work at render time.
//
// Usage: node bake-sprite.mjs <page-url> <out.png> [frames] [columns]
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import puppeteer from 'puppeteer';

const [pageUrl, outFile, framesArg, columnsArg] = process.argv.slice(2);

if (!pageUrl || !outFile) {
    console.error('usage: node bake-sprite.mjs <bake-page-url> <out.png> [frames] [columns]');
    process.exit(1);
}

const frames = Math.max(8, Math.min(96, Number(framesArg) || 48));
const columns = Math.max(4, Math.min(12, Number(columnsArg) || 8));
const rows = Math.ceil(frames / columns);
const tmp = path.join(path.dirname(outFile), '.frames');

fs.rmSync(tmp, { recursive: true, force: true });
fs.mkdirSync(tmp, { recursive: true });

const browser = await puppeteer.launch({
    headless: true,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: ['--no-sandbox', '--enable-gpu', '--ignore-gpu-blocklist', '--use-gl=angle', '--hide-scrollbars'],
});

const page = await browser.newPage();
await page.setViewport({ width: 512, height: 512, deviceScaleFactor: 1 });
page.on('pageerror', (error) => console.error('[pageerror] ' + error.message));

await page.goto(pageUrl, { waitUntil: 'networkidle2', timeout: 120000 });
const ready = await page.evaluate(() => window.__bakeReady);
const error = await page.evaluate(() => window.__error || '');

if (!ready) {
    console.error('bake failed: ' + (error || 'unknown error'));
    await browser.close();
    process.exit(2);
}

for (let i = 0; i < frames; i++) {
    const dataUrl = await page.evaluate((index, total) => window.renderFrame(index, total), i, frames);

    if (!dataUrl) {
        console.error('frame ' + i + ' returned nothing');
        await browser.close();
        process.exit(3);
    }

    fs.writeFileSync(path.join(tmp, 'f_' + String(i).padStart(3, '0') + '.png'), Buffer.from(dataUrl.split(',')[1], 'base64'));
}

await browser.close();

const sheet = spawnSync(process.env.FFMPEG || 'ffmpeg', [
    '-hide_banner', '-v', 'error', '-y',
    '-framerate', '1', '-i', path.join(tmp, 'f_%03d.png'),
    '-vf', `tile=${columns}x${rows}:padding=0:margin=0`,
    '-frames:v', '1',
    outFile,
], { encoding: 'utf8' });

if (sheet.status !== 0) {
    console.error('ffmpeg tile failed: ' + (sheet.stderr || '').slice(-500));
    process.exit(4);
}

console.log(JSON.stringify({
    ok: true,
    out: outFile,
    frames,
    columns,
    rows,
    bytes: fs.statSync(outFile).size,
}));
