// Frames of the on-screen printer's feed running with a fake thermal printer (#388), and the rest check, in headless
// Chrome on ribs02, against a seeded shop (see tools/escpos-documents-check.mjs for the shop and the server):
//   CHROME=... PWCORE=... node tools/escpos-sync-frames.mjs <port> <root> <outdir>
// Scenarios (a USB printer that is faked in the page: connecting takes 1.2 s, each of the two 4 KB writes takes SEND ms):
//   quick: sends in 1 s in all (the paper, about 5 s for this receipt, is the slower)
//   slow:  sends in 7 s (slower than the paper: the feed holds one step short, then finishes)
//   none:  no printer set: the page's own animation, as before
// Frames of the receipt page's printer every 250 ms, with their time since the tap; then the rest check: the receipt after
// the feed ended (a direct print) and after the page's own animation (no printer) must be the same pixels.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import { cliPath } from './cli-path.mjs';
const { chromium } = createRequire(import.meta.url)(process.env.PWCORE);
const [, , port, rootArg, outArg] = process.argv;
const root = cliPath(rootArg, 'root');
const out = cliPath(outArg, 'outdir');
fs.mkdirSync(out, { recursive: true });
const ids = JSON.parse(fs.readFileSync(`${root}/dev/tenants/proof-en/ids.json`, 'utf8'));
const base = `http://127.0.0.1:${port}/proof-en/`;
const fake = (connect, send) => `
const delay = (ms) => new Promise((r) => setTimeout(r, ms));
const dev = { vendorId: 0x0fe6, productId: 0x811e, productName: 'YICHIP POS58 Printer', opened: false,
  configuration: { interfaces: [{ interfaceNumber: 0, alternates: [{ alternateSetting: 0, interfaceClass: 7, endpoints: [{ direction: 'out', type: 'bulk', endpointNumber: 1 }] }] }] },
  async open() { await delay(${connect}); this.opened = true; }, async selectConfiguration() {}, async claimInterface() {}, async selectAlternateInterface() {},
  async releaseInterface() {}, async close() {},
  async transferOut(ep, data) { window.__sentAt = performance.now(); await delay(${send}); window.__doneAt = performance.now(); return { status: 'ok' }; } };
Object.defineProperty(Navigator.prototype, 'usb', { get() { return { getDevices: async () => [dev], requestDevice: async () => dev }; } });
localStorage.setItem('rpos_direct_printer', JSON.stringify({ kind: 'usb', name: 'YICHIP POS58 Printer', vid: 0x0fe6, pid: 0x811e }));`;
const browser = await chromium.launch({ executablePath: process.env.CHROME, args: ['--no-sandbox'] });
const rest = {};
for (const [name, init] of [['quick', fake(1200, 500)], ['slow', fake(1200, 3500)], ['none', '']]) {
    const ctx = await browser.newContext({ viewport: { width: 900, height: 900 } });
    if (init) { await ctx.addInitScript(init); }
    const page = await ctx.newPage();
    await page.goto(base + 'login');
    await page.fill('input[name=username]', 'admin');
    await page.fill('input[name=password]', 'proof-password');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type=submit], input[type=submit]')]);
    await page.goto(base + 'sales/receipt/' + ids.sale[0], { waitUntil: 'load' });
    await page.waitForTimeout(2500); // the page's own animation (a fresh view) is over
    const printer = page.locator('.radiance-printer');
    // the REPRINT line shows the time of this view: not motion, so it is masked in the rest pictures
    const mask = () => page.evaluate(() => { const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT); let n; while ((n = w.nextNode())) { n.data = n.data.replace(/\d\d:\d\d:\d\d [AP]M/g, 'hh:mm:ss'); } });
    if (name === 'none') {
        await page.waitForTimeout(500);
        await mask();
        rest.none = await printer.screenshot({ path: `${out}/rest-none.png` }).then(() => `${out}/rest-none.png`);
        await ctx.close();
        continue;
    }
    const t0 = Date.now();
    await page.click('#show_print_button');
    let n = 0, ended = null;
    while (Date.now() - t0 < 25000) {
        const t = Date.now() - t0;
        const state = await page.evaluate(() => {
            const el = document.querySelector('.radiance-printer');
            return { cls: [...el.classList].filter((c) => c.startsWith('rpos-sync')).join(' '), sent: window.__sentAt ? Math.round(performance.now() - window.__sentAt) : null, done: !!window.__doneAt };
        });
        await printer.screenshot({ path: `${out}/${name}-${String(n++).padStart(2, '0')}-t${String(t).padStart(5, '0')}.png` });
        console.log(name, 't=' + t, JSON.stringify(state));
        if (state.cls.includes('rpos-sync-done') && !ended) { ended = t; break; }
        await page.waitForTimeout(150);
    }
    console.log(name, 'feed ended at', ended, 'ms after the tap');
    await page.waitForTimeout(500);
    if (name === 'quick') { await mask(); await printer.screenshot({ path: `${out}/rest-direct.png` }); }
    await ctx.close();
}
await browser.close();
