// Proof that the browser's receipt reader (window.RposEscpos.readFeed, ts/rpos-escpos.ts) reads a receipt page into the
// SAME blocks as radiance-pos-apps' gen_p310.php does with PHP's HTML5 parser (#383). Run on ribs02 (headless Chrome).
//
//   1. a copy of gen_p310.php that also dumps each receipt's HTML (two edits, in a scratch copy, never committed):
//        sed -e "/is not core\/migrations' copy/,+2d" ...                (drop the migrations-drift check, lines 117-122)
//        sed -e "s/'font_size' => \$read\['font_size'\],/'html' => \$html, 'font_size' => \$read['font_size'],/"
//      then: php gen_p310_html.php <radiance-pos checkout> > p310_html.json
//   2. CHROME=<headless shell> PWCORE=<playwright-core dir> node tools/escpos-reader-check.mjs p310_html.json
//
// Every receipt op of the dump has php.receipt.html (the page's receipt) and php.receipt.blocks (PHP's reading). Each
// HTML is put in headless Chrome inside the same wrapper PHP uses, rpos-escpos.js (public/js, built) reads its
// .radiance-printer-feed, and the two block lists must be equal. Prints a count per template and the first differences.
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
import { cliPath } from './cli-path.mjs';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const [, , input] = process.argv;
if (!input || !process.env.CHROME || !process.env.PWCORE) {
    console.error('usage: CHROME=<chrome-headless-shell> PWCORE=<playwright-core dir> node tools/escpos-reader-check.mjs <p310_html.json>');
    process.exit(2);
}
const { chromium } = createRequire(import.meta.url)(process.env.PWCORE);
const dump = JSON.parse(fs.readFileSync(cliPath(input, 'p310_html.json'), 'utf8'));
const script = fs.readFileSync(path.join(root, 'public/js/rpos-escpos.js'), 'utf8');

const browser = await chromium.launch({ executablePath: process.env.CHROME, args: ['--no-sandbox'] });
const page = await browser.newPage();
await page.route('**/*', (route) => route.abort());
const counts = {};
let bad = 0, total = 0;
for (const [name, c] of Object.entries(dump.cases)) {
    for (const [i, op] of c.ops.entries()) {
        const r = op.php && op.php.receipt;
        if (!r || !r.html) { continue; }
        total++;
        // PHP's wrapper (read_receipt): the HTML in a body; the script runs in the page
        await page.setContent('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' + r.html + '</body></html>');
        await page.addScriptTag({ content: script });
        const blocks = await page.evaluate(() => window.RposEscpos.readFeed(document.querySelector('.radiance-printer-feed')));
        const key = r.template + (r.voided ? '/void' : '') + ' ' + c.lang;
        counts[key] = counts[key] || { ok: 0, bad: 0 };
        try {
            assert.deepEqual(blocks, r.blocks);
            counts[key].ok++;
        } catch (e) {
            counts[key].bad++;
            if (bad++ < 3) { console.error(`DIFF ${name} op ${i} (${key})\n${String(e.message).slice(0, 1500)}`); }
        }
    }
}
await browser.close();
for (const [k, v] of Object.entries(counts)) { console.log(`${k}: ${v.ok} equal, ${v.bad} different`); }
console.log(`reader check: ${total - bad} of ${total} receipts read into exactly PHP's blocks`);
process.exit(bad ? 1 : 0);
