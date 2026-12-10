// Proof that the browser reader (window.RposEscpos.readFeed, data-rpos-escpos pages) reads the BIR X and Z readings, the
// cash count slip and the e-wallet slip of REAL rendered pages without losing a word, and writes the blocks for
// tools/escpos-vectors.mjs --documents (#383). On ribs02, in the build copy, against a seeded shop:
//   php tools/seed-demo.php --build $PWD/dev/tenants/proof --yes --start 2026-10-26
//   php tools/escpos-documents-prep.php $PWD <port>          (proof-en / proof-fil copies of it, admin / proof-password)
//   php -S 127.0.0.1:<port> dev/router.php &                  (kill it by PID after)
//   CHROME=<headless shell> PWCORE=<playwright-core dir> node tools/escpos-documents-check.mjs <port> $PWD pages.json
// Each page is read inside the page itself; the characters of the read blocks (white space aside) must equal the
// characters the paper shows (the page's text without print_hide and the signature lines), in order.
// logs in to each proof shop, opens every reading / slip print page it can, reads it with window.RposEscpos.readFeed
// in the page itself, checks that no word of the printed page is lost, and writes {name, lang, kind, blocks}
import { createRequire } from 'node:module';
import fs from 'node:fs';
import { cliPath } from './cli-path.mjs';
const { chromium } = createRequire(import.meta.url)(process.env.PWCORE);
const [, , port, rootArg, outArg] = process.argv;
const root = cliPath(rootArg, 'root');
const out = cliPath(outArg, 'outdir');
const browser = await chromium.launch({ executablePath: process.env.CHROME, args: ['--no-sandbox'] });
const results = [];
let bad = 0;
for (const [slug, lang] of [['proof-en', 'en-US'], ['proof-fil', 'tl-PH']]) {
    const base = `http://127.0.0.1:${port}/${slug}/`;
    const ids = JSON.parse(fs.readFileSync(`${root}/dev/tenants/${slug}/ids.json`, 'utf8'));
    const ctx = await browser.newContext({ viewport: { width: 1000, height: 900 } });
    const page = await ctx.newPage();
    await page.goto(base + 'login');
    await page.fill('input[name=username]', 'admin');
    await page.fill('input[name=password]', 'proof-password');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }).catch(() => {}), page.click('button[type=submit], input[type=submit]')]);
    const urls = [];
    // the readings: the screen's own links to print (X, Z open, Z closed ones), plus the plain ones
    for (const form of ['x_reading', 'z_reading']) {
        urls.push([form, 'reading', `reports/bir/${form}?format=print`]);
        await page.goto(base + `reports/bir/${form}`, { waitUntil: 'load' });
        const hrefs = await page.$$eval('a[href]', (as) => as.map((a) => a.getAttribute('href')).filter((h) => /z=\d+/.test(h || '') || /format=print/.test(h || '')));
        let n = 0;
        for (const h of [...new Set(hrefs)]) {
            const abs = new URL(h, page.url());
            abs.searchParams.set('format', 'print');
            const rel = abs.pathname.replace(new URL(base).pathname, '') + abs.search;
            if (n++ < 4 && !urls.some((u) => u[2] === rel)) { urls.push([form + '-' + n, 'reading', rel]); }
        }
    }
    for (const day of ['2026-11-17', '2026-11-10', '2026-11-03']) { urls.push(['x_reading-' + day, 'reading', `reports/bir/x_reading?day=${day}&format=print`]); }
    ids.cashups.forEach((id) => urls.push(['cashup-' + id, 'slip', 'cashups/slip/' + id]));
    ids.cashups.slice(0, 1).forEach((id) => urls.push(['cashup-a4-' + id, 'slip', 'cashups/slip/' + id + '?paper=a4']));
    ids.wallet.forEach((id) => urls.push(['ewallet-' + id, 'slip', 'cashups/ewallet_slip/' + id]));
    for (const [name, kind, rel] of urls) {
        const res = await page.goto(base + rel, { waitUntil: 'load' });
        const feedOk = await page.$('[data-rpos-escpos]');
        if (!res || res.status() !== 200 || !feedOk) { console.log('skip', lang, name, res && res.status(), rel); continue; }
        const got = await page.evaluate(() => {
            const feed = document.querySelector('[data-rpos-escpos]');
            const blocks = window.RposEscpos.readFeed(feed);
            // the words the paper shows: the feed's text without what print_hide hides
            const clone = feed.cloneNode(true);
            clone.querySelectorAll('.print_hide, .rpos-cashup-slip-sign-line').forEach((e) => e.remove());
            return { blocks, text: clone.textContent };
        });
        const squash = (t) => t.replace(/[\u00a0\s]+/g, '');
        const fromBlocks = [];
        const addCell = (c) => c[0].forEach((r) => fromBlocks.push(r[0]));
        got.blocks.forEach((b) => { if (b[0] === 'L') addCell(b[1]); else if (b[0] === 'R') b[2].forEach(addCell); else if (b[0] === 'V') b[1].forEach(addCell); });
        const a = squash(got.text), b = squash(fromBlocks.join('').replace(/_{24}/g, ''));
        const same = a === b;
        if (!same) {
            bad++;
            let i = 0; while (a[i] === b[i]) i++;
            console.log('DIFF at', i, JSON.stringify(a.slice(Math.max(0, i - 30), i + 40)), 'vs', JSON.stringify(b.slice(Math.max(0, i - 30), i + 40)));
        }
        console.log(same ? 'ok' : 'BAD', lang, name, got.blocks.length + ' blocks', same ? '' : '');
        results.push({ name, lang, kind, url: rel, blocks: got.blocks, wordsEqual: same });
    }
    await ctx.close();
}
await browser.close();
fs.writeFileSync(out, JSON.stringify({ pages: results }));
console.log(`${results.length} pages, ${bad} with lost words`);
