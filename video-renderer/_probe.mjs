import puppeteer from 'puppeteer';
const browser = await puppeteer.launch({
    headless: true,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: ['--no-sandbox', '--enable-gpu', '--ignore-gpu-blocklist', '--hide-scrollbars', '--force-device-scale-factor=1'],
});
const page = await browser.newPage();
await page.setViewport({ width: 2000, height: 520, deviceScaleFactor: 1 });
page.on('console', (m) => console.error('[page] ' + m.text()));
page.on('pageerror', (e) => console.error('[pageerror] ' + e.message));
await page.goto('http://127.0.0.1:8012/_avatar-probe.html', { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.waitForFunction('window.__probeReady === true', { timeout: 90000 });
await page.screenshot({ path: 'C:/Users/Admin/Downloads/YTautomation/laravel-3-livliv-narration-manager/storage/app/probe.png' });
await browser.close();
console.log('ok');
