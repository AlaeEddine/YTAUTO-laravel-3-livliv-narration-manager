import fs from 'node:fs';
import puppeteer from 'puppeteer';

const jobs = [
    { id: 22, url: 'http://l3.ytauto.local/render/22?expires=1794792704&signature=ce24ba37999214889998a879fe3f45a471535f5750492ae9880946351964a2e4', times: [0.7, 1.7, 3.5, 7, 12, 18, 24, 30.5] },
    { id: 21, url: 'http://l3.ytauto.local/render/21?expires=1794792704&signature=e60ae8fc5257a357c20b5d39d52abde43477404c164549e1e5d95187c4ab69f9', times: [1.7, 10, 40, 80, 120, 133] },
];

const browser = await puppeteer.launch({
    headless: true,
    ignoreDefaultArgs: ['--disable-gpu'],
    args: ['--no-sandbox', '--enable-gpu', '--ignore-gpu-blocklist', '--hide-scrollbars', '--force-device-scale-factor=1'],
});

for (const job of jobs) {
    const page = await browser.newPage();
    await page.setViewport({ width: 1920, height: 1080, deviceScaleFactor: 1 });
    page.on('console', (m) => console.error('[job ' + job.id + '] ' + m.text()));
    page.on('pageerror', (e) => console.error('[job ' + job.id + ' pageerror] ' + e.message));
    await page.goto(job.url, { waitUntil: 'domcontentloaded', timeout: 120000 });
    await page.waitForFunction('typeof window.renderPreview === "function"', { timeout: 60000 });
    const frames = await page.evaluate(async (times) => window.renderPreview(times), job.times);
    frames.forEach((dataUrl, i) => {
        const file = '../storage/app/preview/job' + job.id + '_t' + String(job.times[i]).replace('.', '_') + '.jpg';
        fs.writeFileSync(file, Buffer.from(dataUrl.split(',')[1], 'base64'));
        console.log('saved ' + file);
    });
    await page.close();
}

await browser.close();
