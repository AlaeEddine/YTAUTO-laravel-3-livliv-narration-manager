import puppeteer from 'puppeteer';
const browser = await puppeteer.launch({ headless: true, ignoreDefaultArgs: ['--disable-gpu'], args: ['--no-sandbox','--enable-gpu','--ignore-gpu-blocklist','--hide-scrollbars'] });
const page = await browser.newPage();
await page.setViewport({ width: 1920, height: 1080, deviceScaleFactor: 1 });
await page.goto('http://127.0.0.1:8012/_avatar-bench2.html', { waitUntil: 'domcontentloaded', timeout: 60000 });
await page.waitForFunction('window.__bench !== undefined', { timeout: 120000 });
console.log(await page.evaluate('window.__bench'));
await browser.close();
