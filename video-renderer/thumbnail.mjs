import fs from 'node:fs';
import path from 'node:path';
import puppeteer from 'puppeteer';

/**
 * Captures the signed /render/thumbnail/{job} page as a 1280x720 JPEG,
 * ready for YouTube upload. Runs headless Chrome, waits for the avatar
 * image and the web fonts, then screenshots the viewport.
 */

function arg(name, fallback = null) {
  const raw = process.argv.slice(2);
  const index = raw.indexOf('--' + name);
  return index >= 0 && raw[index + 1] ? raw[index + 1] : fallback;
}

const url = arg('url');
const out = arg('out');

if (!url || !out) {
  process.stderr.write('Usage: node thumbnail.mjs --url <signed-url> --out <file.jpg>\n');
  process.exit(2);
}

fs.mkdirSync(path.dirname(out), { recursive: true });

let browser = null;

try {
  browser = await puppeteer.launch({
    headless: true,
    protocolTimeout: 120000,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-dev-shm-usage',
      '--enable-gpu',
      '--ignore-gpu-blocklist',
      '--hide-scrollbars',
      '--force-device-scale-factor=1',
    ],
  });

  const page = await browser.newPage();
  await page.setViewport({ width: 1280, height: 720, deviceScaleFactor: 1 });
  await page.goto(url, { waitUntil: 'networkidle0', timeout: 90000 });
  await page.waitForFunction('window.__thumbReady === true', { timeout: 20000 }).catch(() => {});
  await new Promise((resolve) => setTimeout(resolve, 350));

  await page.screenshot({ path: out, type: 'jpeg', quality: 90 });
  process.stdout.write('RESULT ' + JSON.stringify({ ok: true, path: out, bytes: fs.statSync(out).size }) + '\n');
  process.exitCode = 0;
} catch (error) {
  process.stderr.write('thumbnail capture failed: ' + error.message + '\n');
  process.exitCode = 1;
} finally {
  if (browser) {
    await browser.close().catch(() => {});
  }
}
