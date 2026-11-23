import fs from 'node:fs';
import puppeteer from 'puppeteer';

const url = process.env.PREVIEW_URL;
if (!url) { console.error('PREVIEW_URL is required'); process.exit(1); }

const times = (process.argv[2] || '1.0,3.5,24.6').split(',').map(Number);

const browser = await puppeteer.launch({
    headless: true,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: ['--no-sandbox', '--enable-gpu', '--ignore-gpu-blocklist', '--hide-scrollbars', '--force-device-scale-factor=1'],
});
const page = await browser.newPage();
await page.setViewport({ width: 1920, height: 1080, deviceScaleFactor: 1 });
page.on('console', (m) => console.error('[page] ' + m.text()));
page.on('pageerror', (e) => console.error('[pageerror] ' + e.message));
page.on('response', (r) => { if (r.status() >= 400) console.error('[http ' + r.status() + '] ' + r.url()); });
await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 120000 });
await page.waitForFunction('typeof window.renderPreview === "function"', { timeout: 60000 });
const frames = await page.evaluate(async (values) => window.renderPreview(values), times);
console.error('[objectDrawn] ' + await page.evaluate(() => window.__objectDrawn || 0) + ' sprite=' + await page.evaluate(() => Boolean(window.__object))); console.error('[art] ' + await page.evaluate(() => window.__art || '-')); console.error('[palette] ' + JSON.stringify(await page.evaluate(() => window.__palette || null)));
fs.mkdirSync('../storage/app/preview', { recursive: true });
frames.forEach((d, i) => {
    const name = '../storage/app/preview/pose_' + times[i].toFixed(1) + '.jpg';
    fs.writeFileSync(name, Buffer.from(d.split(',')[1], 'base64'));
    console.log('wrote ' + name);
});
await browser.close();


