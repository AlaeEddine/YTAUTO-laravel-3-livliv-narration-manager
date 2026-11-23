import puppeteer from 'puppeteer';
const browser = await puppeteer.launch({
    headless: true,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: ['--no-sandbox', '--enable-gpu', '--ignore-gpu-blocklist', '--hide-scrollbars', '--force-device-scale-factor=1'],
});
const page = await browser.newPage();
await page.setViewport({ width: 1920, height: 1080, deviceScaleFactor: 1 });
page.on('console', (m) => console.error('[page] ' + m.text()));
page.on('pageerror', (e) => console.error('[pageerror] ' + e.message));
await page.goto('http://127.0.0.1:8012/_avatar-bench.html', { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.waitForFunction('window.__bench !== undefined', { timeout: 180000 });
console.log(await page.evaluate('window.__bench'));
await browser.close();
