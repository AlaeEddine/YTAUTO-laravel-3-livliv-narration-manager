import fs from 'node:fs';
import puppeteer from 'puppeteer';

const url = process.env.PREVIEW_URL;
if (!url) { console.error('PREVIEW_URL required'); process.exit(1); }

const browser = await puppeteer.launch({
    headless: true,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: ['--no-sandbox', '--enable-gpu', '--ignore-gpu-blocklist', '--hide-scrollbars', '--force-device-scale-factor=1'],
});
const page = await browser.newPage();
await page.setViewport({ width: 1920, height: 1080 });
page.on('pageerror', (e) => console.error('[pageerror] ' + e.message));
await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 120000 });
await page.waitForFunction('typeof window.renderPreview === "function"', { timeout: 60000 });
await page.evaluate(async () => window.renderPreview([2.0]));
const shot = await page.evaluate(() => {
    const src = document.getElementById('avatar');
    const out = document.createElement('canvas');
    out.width = src.width;
    out.height = src.height;
    const g = out.getContext('2d');
    g.drawImage(src, 0, 0);
    return { w: src.width, h: src.height, data: out.toDataURL('image/png') };
});
fs.mkdirSync('../storage/app/preview', { recursive: true });
fs.writeFileSync('../storage/app/preview/avatar_raw.png', Buffer.from(shot.data.split(',')[1], 'base64'));
console.log('avatar canvas ' + shot.w + 'x' + shot.h + ' -> avatar_raw.png');
await browser.close();
