/*
 * The tutorials' recording kit (#103; owner, 2026-10-25: "tutorial gifs / vids", 2026-10-27: Sinag presents them).
 * Each clip is a real run of the POS in a browser (Playwright, headless), recorded as a video, with Sinag (the footer's
 * own sun, its faces from rpos-toast.css) in a corner saying each step in a speech bubble, a pointer that moves like a
 * hand, and a red box around what to tap. A title card first, an end card last. Never on a client shop: on the local
 * tutorial shop (tools/tutorials/README.md), its data plainly SAMPLE.
 *
 *   const kit = require('./kit.cjs');
 *   const t = await kit.open({ playwright, base, state, out, name });
 *   await t.title('Paano magbenta', 'Kahera');
 *   await t.say('I-type ang pangalan ng item.', 'info');
 *   await t.click('#item'); await t.type('#item', 'Bio');
 *   await t.end('Ayan, tapos na ang benta!');
 *   await t.close();                       // the video: <out>/<name>.webm
 */
const fs = require('fs');
const path = require('path');

const STYLE = `
[data-rpos-tutorials-offer] { display: none !important; }
#rpos-tut-layer { position: fixed; inset: 0; z-index: 2147483000; pointer-events: none; margin: 0; padding: 0; width: auto; height: auto; border: 0; background: transparent; overflow: visible; font-family: 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
#rpos-tut-dot { position: fixed; left: 0; top: 0; width: 22px; height: 22px; margin: -11px 0 0 -11px; border-radius: 50%; background: rgba(239, 68, 68, .35); border: 2px solid #ef4444; box-shadow: 0 0 0 4px rgba(239, 68, 68, .15); transition: transform .12s ease; }
#rpos-tut-keys { position: fixed; left: 50%; top: 42%; transform: translate(-50%, -50%); display: flex; gap: 10px; align-items: center; padding: 14px 22px; font: 800 34px/1 system-ui, sans-serif; color: #0c1d38; background: rgba(255, 251, 235, .96); border: 2px solid #f59e0b; border-radius: 18px; box-shadow: 0 12px 40px rgba(12, 29, 56, .25); opacity: 0; transition: opacity .2s ease; pointer-events: none; }
#rpos-tut-keys.is-on { opacity: 1; }
#rpos-tut-keys kbd { padding: 8px 14px; font: inherit; background: #fff; border: 2px solid #cbd5e1; border-bottom-width: 5px; border-radius: 10px; }
#rpos-tut-dot.is-down { transform: scale(.7); background: rgba(239, 68, 68, .6); }
#rpos-tut-box { position: fixed; border: 3px solid #ef4444; border-radius: 10px; box-shadow: 0 0 0 4px rgba(239, 68, 68, .18); opacity: 0; transition: opacity .2s ease, left .25s ease, top .25s ease, width .25s ease, height .25s ease; }
#rpos-tut-box.is-on { opacity: 1; }
#rpos-tut-guide { position: fixed; bottom: 18px; display: flex; align-items: flex-end; gap: 10px; max-width: 560px; transition: opacity .25s ease, transform .25s ease; }
#rpos-tut-guide.is-left { left: 18px; } #rpos-tut-guide.is-right { right: 18px; flex-direction: row-reverse; }
#rpos-tut-guide.is-off { opacity: 0; transform: translateY(12px); }
#rpos-tut-guide .rpos-tut-sun { flex: none; width: 104px; height: 104px; filter: drop-shadow(0 4px 10px rgba(0,0,0,.25)); }
#rpos-tut-guide .rpos-tut-sun .rpos-sinag { display: block; width: 100%; height: 100%; }
#rpos-tut-bubble { position: relative; margin-bottom: 30px; padding: 12px 16px; font-size: 19px; line-height: 1.35; font-weight: 600; color: #0c1d38; background: #fff; border: 2px solid #fbbf24; border-radius: 16px; box-shadow: 0 10px 28px rgba(12, 29, 56, .22); }
#rpos-tut-bubble small { display: block; margin-bottom: 2px; font-size: 13px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; color: #d97706; }
#rpos-tut-card { position: fixed; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 14px; text-align: center; color: #fff; background: radial-gradient(1200px 600px at 50% 0%, #fde68a 0%, #f59e0b 35%, #0c4a6e 100%); opacity: 0; transition: opacity .35s ease; }
#rpos-tut-card.is-on { opacity: 1; }
#rpos-tut-card .rpos-tut-sun { width: 150px; height: 150px; filter: drop-shadow(0 8px 20px rgba(0,0,0,.3)); }
#rpos-tut-card .rpos-tut-sun .rpos-sinag { display: block; width: 100%; height: 100%; }
/* Sinag stands still in the videos (#220): its turning rays and swaying hands change every frame, which doubled each
   clip's size past the 3 MB a shop's line takes (tests/TutorialsTest); its faces and words still change */
.rpos-sinag, .rpos-sinag * { animation: none !important; }
#rpos-tut-card h1 { margin: 0; font-size: 46px; font-weight: 800; text-shadow: 0 2px 12px rgba(0,0,0,.25); }
#rpos-tut-card p { margin: 0; font-size: 22px; font-weight: 600; opacity: .95; }
#rpos-tut-print { position: fixed; inset: 0; z-index: 2147482000; display: flex; align-items: center; justify-content: center; background: rgba(15, 23, 42, .55); font-family: 'Segoe UI', Roboto, Arial, sans-serif; }
#rpos-tut-print > div { width: 360px; padding: 20px 22px; color: #1f2937; background: #fff; border-radius: 12px; box-shadow: 0 20px 50px rgba(0,0,0,.35); }
#rpos-tut-print h2 { margin: 0 0 12px; font-size: 20px; } #rpos-tut-print p { margin: 6px 0; font-size: 14px; color: #4b5563; }
#rpos-tut-print .rpos-tut-print-go { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
#rpos-tut-print span { display: inline-block; padding: 8px 18px; font-size: 14px; font-weight: 600; border-radius: 999px; border: 1px solid #d1d5db; }
#rpos-tut-print span.is-go { color: #fff; background: #1a73e8; border-color: #1a73e8; }
#rpos-tut-card .rpos-tut-brand { margin-top: 18px; font-size: 15px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; opacity: .85; }
`;

/** The layer, made again after every page load; it reads the kit's state from window.__rposTut */
const LAYER = `(() => {
  const s = window.__rposTut || {};
  if (!document.body) { return; }
  let layer = document.getElementById('rpos-tut-layer');
  if (!layer) {
    const st = document.createElement('style'); st.textContent = ${JSON.stringify(STYLE)}; document.head.appendChild(st);
    layer = document.createElement('div'); layer.id = 'rpos-tut-layer';
    // in the top layer (a popover), so a dialog the page opens does not cover Sinag, the pointer or the box
    layer.setAttribute('popover', 'manual');
    layer.innerHTML = '<div id="rpos-tut-box"></div><div id="rpos-tut-guide" class="is-left is-off"><div class="rpos-tut-sun"></div><div id="rpos-tut-bubble"></div></div><div id="rpos-tut-card"><div class="rpos-tut-sun"></div><h1></h1><p></p><div class="rpos-tut-brand">Radiance POS V3</div></div><div id="rpos-tut-dot"></div><div id="rpos-tut-keys"></div>';
    document.body.appendChild(layer);
    try { layer.showPopover(); } catch (e) {}
    document.addEventListener('mousemove', (e) => { const d = document.getElementById('rpos-tut-dot'); if (d) { d.style.left = e.clientX + 'px'; d.style.top = e.clientY + 'px'; } }, true);
    document.addEventListener('mousedown', () => document.getElementById('rpos-tut-dot')?.classList.add('is-down'), true);
    document.addEventListener('mouseup', () => document.getElementById('rpos-tut-dot')?.classList.remove('is-down'), true);
    // Sinag: the footer's own (modules/templates/views/sinag.php, #220: the layered picture), its faces shown by the
    // page's stylesheet; the footer's first: another Sinag on the page may be hidden (the tutorials' offer). Always the
    // plain Sinag (owner, 2026-11-07): the tutorial shops have SINAG_SEASON=off, and a season's layers are left out of
    // the copy all the same; the copy moves on its own (not paused, not turned by the footer's mouse-follow)
    const sun = document.querySelector('[data-rpos-sinag]') || document.querySelector('.rpos-sinag');
    layer.querySelectorAll('.rpos-tut-sun').forEach((box) => {
      if (!sun) { return; }
      const c = sun.cloneNode(true);
      c.querySelectorAll('.rpos-sl-behind, .rpos-sl-mid, .rpos-sl-features, .rpos-sl-hat, .rpos-sl-held, .rpos-sl-decor, .rpos-sl-front').forEach((l) => l.remove());
      ['id', 'data-season', 'data-rpos-sinag', 'data-away', 'data-hold'].forEach((a) => c.removeAttribute(a));
      c.querySelectorAll('.rpos-sinag-body, .rpos-sinag-face, .rpos-sinag-eyes').forEach((el) => { el.style.transform = ''; });
      box.appendChild(c);
    });
    const foot = document.querySelector('[data-rpos-sinag]'); if (foot) { foot.style.visibility = 'hidden'; }
  }
  // a dialog opened after the layer is above it: put the layer back on top
  if (document.querySelector('dialog[open]') && layer.matches(':popover-open')) { try { layer.hidePopover(); layer.showPopover(); } catch (e) {} }
  const dot = document.getElementById('rpos-tut-dot'); if (s.x !== undefined) { dot.style.left = s.x + 'px'; dot.style.top = s.y + 'px'; }
  const guide = document.getElementById('rpos-tut-guide');
  guide.className = (s.side === 'right' ? 'is-right' : 'is-left') + (s.text ? '' : ' is-off');
  document.getElementById('rpos-tut-bubble').innerHTML = s.text ? (s.step ? '<small>' + s.step + '</small>' : '') + s.text : '';
  layer.querySelectorAll('.rpos-tut-sun .rpos-sinag').forEach((el) => el.setAttribute('data-face', s.face || ''));
  const card = document.getElementById('rpos-tut-card');
  card.classList.toggle('is-on', !!s.card);
  card.querySelector('h1').textContent = (s.card && s.card[0]) || '';
  card.querySelector('p').textContent = (s.card && s.card[1]) || '';
  const keys = document.getElementById('rpos-tut-keys');
  if (keys) { keys.innerHTML = s.keys ? s.keys.split('+').map((k) => '<kbd>' + k.trim() + '</kbd>').join('<span>+</span>') : ''; keys.classList.toggle('is-on', !!s.keys); }
  const box = document.getElementById('rpos-tut-box');
  if (s.box) { Object.assign(box.style, { left: s.box.x - 6 + 'px', top: s.box.y - 6 + 'px', width: s.box.w + 12 + 'px', height: s.box.h + 12 + 'px' }); box.classList.add('is-on'); } else { box.classList.remove('is-on'); }
})()`;

const wait = (ms) => new Promise((r) => setTimeout(r, ms));

async function open({ playwright, base, state, out, name, lang = 'tl', viewport = { width: 1280, height: 720 } }) {
    const browser = await playwright.chromium.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', args: ['--no-sandbox'] });
    const dir = fs.mkdtempSync(path.join(out, '.rec-'));
    const ctx = await browser.newContext({ viewport, storageState: state, recordVideo: { dir, size: viewport }, deviceScaleFactor: 1 });
    // a receipt's print (window.print after a sale) shows, in the recording only, a printer window where the browser's
    // would be, until the clip presses its Print; what the page does after the print (back to the register) waits for it,
    // as it waits for the browser's own (a headless print is instant)
    await ctx.addInitScript(() => {
        const later = window.setTimeout.bind(window);
        let printed = 0;
        let open = false;
        window.print = () => {
            printed = Date.now();
            open = true;
            const d = document.createElement('div');
            d.id = 'rpos-tut-print';
            d.innerHTML = '<div><h2>🖨 Print</h2><p>Destination: <b>Receipt printer</b></p><p>Pages: All · Copies: 1</p><div class="rpos-tut-print-go"><span>Cancel</span><span class="is-go" id="rpos-tut-print-go">Print</span></div></div>';
            d.addEventListener('click', (e) => { if (e.target.closest('span')) { d.remove(); open = false; } });
            document.body.appendChild(d);
        };
        // the browser's "are you sure?" (hx-confirm): the question shown for a moment, then OK (a headless one has no box)
        window.confirm = (text) => {
            const d = document.createElement('div');
            d.id = 'rpos-tut-print';
            d.innerHTML = '<div><h2>' + String(text).replace(/[<&]/g, (c) => (c === '<' ? '&lt;' : '&amp;')) + '</h2><div class="rpos-tut-print-go"><span>Cancel</span><span class="is-go">OK</span></div></div>';
            document.body.appendChild(d);
            later(() => d.remove(), 2200);
            return true;
        };
        window.setTimeout = (fn, ms, ...rest) => {
            if (Date.now() - printed >= 300) { return later(fn, ms, ...rest); }
            const go = () => (open ? later(go, 150) : later(fn, Math.max(ms || 0, 600), ...rest));
            return later(go, 0);
        };
    });
    // the live stream (GET <shop>/live, server-sent events) holds one of the local server's two workers the whole
    // time, so every page waited on the other: not needed in a recording, it is left out
    await ctx.route((url) => /\/live$/.test(url.pathname), (route) => route.abort());
    const page = await ctx.newPage();
    const s = { text: '', face: 'info', side: 'left', card: null, box: null, step: '', keys: '', x: viewport.width / 2, y: viewport.height / 2 };
    const sync = async () => {
        await page.evaluate(([st, layer]) => { window.__rposTut = st; (0, eval)(layer); }, [s, LAYER]).catch(() => {});
    };
    page.on('load', () => { void sync(); });
    // a new page: what was boxed on the last one is gone
    page.on('framenavigated', (f) => { if (f === page.mainFrame()) { s.box = null; } });
    const started = Date.now();
    let n = 0;
    // Sinag's voice (#145): every line said, with when (seconds since the recording began); its length when the voice
    // is already made (TUTORIAL_VOICE: voice.sh's durations.json), so the clip waits for the words
    const lines = [];
    const durations = (() => { try { return JSON.parse(fs.readFileSync(process.env.TUTORIAL_VOICE, 'utf8'))[lang] || {}; } catch (e) { return {}; } })();
    const spoken = (html) => String(html).replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim();
    const speak = async (text, ms, kind = 'note') => {
        const words = spoken(text);
        if (words === '') { await wait(ms); return; }
        lines.push({ text: words, at: (Date.now() - started) / 1000, kind });
        // no voice yet: about the time it takes to read it aloud, so the first take is close to the voiced one
        const long = durations[words] !== undefined ? durations[words] * 1000 + 350 : Math.max(ms, words.length * 62);
        await wait(Math.max(ms, long));
    };

    const t = {
        page,
        base,
        lang,
        /** the numbered steps said, in order (written under the video: steps.cjs) */
        steps: [],
        /** the words in the recording's language (#142): Taglish, or English for the English video (TUTORIAL_LANG=en) */
        l: (tl, en) => (lang === 'en' ? en : tl),
        /** a clean register (a sale left from an earlier take is cancelled); before the title card, so it is not shown */
        async reset() {
            await page.goto(base + 'home', { waitUntil: 'load' });
            const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
            const headers = { 'X-CSRF-Token': token, 'HX-Request': 'true' };
            await page.request.post(base + 'sales/cancel', { headers });
            await page.request.post(base + 'sales/change_mode', { headers, form: { mode: 'sale' } });
            await page.request.post(base + 'receivings/cancel_receiving', { headers });
        },
        /** one value from the tutorial shop's own file (read only: TUTORIAL_DB), e.g. the card just made */
        value(sql) {
            const { DatabaseSync } = require('node:sqlite');
            const db = new DatabaseSync(process.env.TUTORIAL_DB || path.join(__dirname, '../../dev/tenants/tutorial/pos.sqlite'), { readOnly: true });
            const row = db.prepare(sql).get();
            db.close();
            return row ? Object.values(row)[0] : null;
        },
        /** the newest completed sale of the tutorial shop (read only, its own file: TUTORIAL_DB), as "POS <id>" */
        newestSale() {
            const { DatabaseSync } = require('node:sqlite');
            const db = new DatabaseSync(process.env.TUTORIAL_DB || path.join(__dirname, '../../dev/tenants/tutorial/pos.sqlite'), { readOnly: true });
            const row = db.prepare('SELECT max(s.sale_id) AS id FROM sales s WHERE s.sale_status = 0 AND s.sale_type = 0 AND (SELECT SUM(i.quantity_purchased) FROM sales_items i WHERE i.sale_id = s.sale_id) > 0').get();
            db.close();
            return 'POS ' + row.id;
        },
        /**
         * A sale rung before the title card (not in the video): an item, cash, Complete, the receipt's print pressed; for
         * a clip about what is done to a sale afterwards (void, reprint). Returns its "POS <id>".
         */
        async ringQuietly(query = 'Parace', cash = '200') {
            await page.goto(base + 'sales', { waitUntil: 'load' });
            await page.locator('#item').click();
            await page.locator('#item').pressSequentially(query, { delay: 40 });
            await page.locator('.rpos-suggest[data-for="item"] .rpos-suggest-item').first().waitFor({ timeout: 10000 });
            await page.locator('.rpos-suggest[data-for="item"] .rpos-suggest-item').first().click();
            await page.waitForSelector('#register .rpos-stepper', { timeout: 10000 });
            await page.locator('#amount_tendered').fill('');
            await page.locator('#amount_tendered').pressSequentially(cash, { delay: 40 });
            await page.click('#add_payment_button');
            await page.waitForSelector('#finish_sale_button:not([disabled])', { timeout: 10000 });
            await wait(400);
            await page.click('#finish_sale_button');
            await page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
            await page.waitForSelector('#rpos-tut-print-go', { timeout: 8000 }).catch(() => {});
            await page.click('#rpos-tut-print-go').catch(() => {});
            await page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
            return t.newestSale();
        },
        /** pick an option of a POS picker (a bootstrap-select look-alike): its button, then the option (by value) */
        async pick(selector, value, { after = 600 } = {}) {
            const wrap = page.locator(selector).first().locator('xpath=ancestor::*[@data-rpos-picker][1]');
            await t.click(wrap.locator('button.dropdown-toggle').first(), { after: 500 });
            await t.click(wrap.locator('a.dropdown-item[data-value="' + value + '"]').first(), { after });
        },
        /** choose in a select of the shop: a POS picker through its menu, a plain select directly; by value */
        async choose(selector, value, { after = 600 } = {}) {
            const picker = await page.locator(selector).first().evaluate((el) => !!el.closest('[data-rpos-picker]')).catch(() => false);
            if (picker) { await t.pick(selector, value, { after }); return; }
            await t.select(selector, value, { after });
        },
        /** go to an address of the shop and wait for it to settle */
        async go(where) {
            await page.goto(base + where, { waitUntil: 'load' });
            await sync();
            await wait(500);
        },
        async title(title, subtitle = '', ms = 2600) {
            t.titleWords = spoken(title);
            s.card = [title, subtitle]; await sync();
            t.lead = (Date.now() - started) / 1000;
            await speak(title, ms, 'title');
            s.card = null; await sync(); await wait(400);
        },
        /** Sinag says a step (face: info, success, warning, danger; side: where Sinag sits, left or right) */
        /** Sinag says a step (face: info, success, warning, danger; side: where Sinag sits, left or right; voice: the words
         * spoken when they differ from the bubble's, e.g. without a receipt's number) */
        async say(text, face = 'info', { side, numbered = true, ms = 1300, voice } = {}) {
            if (numbered) { n++; }
            Object.assign(s, { text, face, step: numbered ? t.l('Hakbang ', 'Step ') + n : '' });
            if (side) { s.side = side; }
            // the steps written under the video are these (steps.cjs): the bubble's words, not a voice-only variant
            if (numbered) { t.steps.push(spoken(text)); }
            await sync(); await speak(voice ?? text, ms, numbered ? 'step' : 'note');
        },
        quiet: async () => { s.text = ''; await sync(); },
        /** move the pointer to the element, slowly, and box it */
        async point(sel, { ms = 420 } = {}) {
            let el = typeof sel === 'string' ? page.locator(sel).first() : sel;
            // a POS picker's select is hidden: its button is what shows
            if (await el.evaluate((e) => e.tagName === 'SELECT' && !!e.closest('[data-rpos-picker]')).catch(() => false)) {
                el = el.locator('xpath=ancestor::*[@data-rpos-picker][1]').locator('button.dropdown-toggle').first();
            }
            await el.scrollIntoViewIfNeeded().catch(() => {});
            await el.waitFor({ state: 'visible', timeout: 10000 });
            // wait for it to stop moving (an opening dialog, a list that fills)
            let box = await el.boundingBox();
            for (let i = 0; i < 10; i++) { await wait(80); const b = await el.boundingBox(); if (b && box && Math.abs(b.x - box.x) < 1 && Math.abs(b.y - box.y) < 1) { break; } box = b; }
            s.box = { x: box.x, y: box.y, w: box.width, h: box.height }; await sync();
            const tx = box.x + box.width / 2; const ty = box.y + box.height / 2;
            await page.mouse.move(tx, ty, { steps: 20 });
            s.x = tx; s.y = ty;
            await wait(ms);
            return el;
        },
        async click(sel, opts = {}) {
            const el = await t.point(sel, opts);
            await page.mouse.down(); await wait(90); await page.mouse.up();
            s.box = null; await sync(); await wait(opts.after ?? 450);
            return el;
        },
        async type(sel, text, { delay = 95, after = 450 } = {}) {
            const el = await t.point(sel, { ms: 250 });
            await el.click();
            await el.pressSequentially(text, { delay });
            s.box = null; await sync(); await wait(after);
            return el;
        },
        async select(sel, value, { after = 500 } = {}) {
            const el = await t.point(sel, { ms: 300 });
            await el.selectOption(value);
            s.box = null; await sync(); await wait(after);
        },
        unbox: async () => { s.box = null; await sync(); },
        /** a key or keys pressed, shown big on the screen while it happens (the keyboard shortcuts' clip) */
        async press(combo, { label, ms = 1100, after = 600 } = {}) {
            s.keys = label || combo.replace(/Alt/g, 'ALT').replace(/Escape/g, 'ESC'); await sync();
            await wait(500);
            await page.keyboard.press(combo);
            await wait(ms);
            s.keys = ''; await sync(); await wait(after);
        },
        wait,
        async end(text, ms = 2600) {
            s.box = null; Object.assign(s, { text, face: 'success', step: '' }); await sync(); await speak(text, ms, 'end');
            s.text = ''; s.card = [t.l('Ayan na!', 'All done!'), text]; await sync(); await speak(t.l('Ayan na!', 'All done!'), 1800, 'card');
            t.until = (Date.now() - started) / 1000;
        },
        /** the video, as <out>/<name>.webm; the seconds before the title card are its lead (trimmed by encode.sh) */
        async close() {
            const video = page.video();
            await ctx.close();
            const file = await video.path();
            fs.copyFileSync(file, path.join(out, name + '.webm'));
            fs.writeFileSync(path.join(out, name + '.json'), JSON.stringify({ lead: Math.max(0, (t.lead || 0) - 0.2), until: t.until || null, lang, lines, steps: t.steps, title: t.titleWords || '' }));
            fs.rmSync(dir, { recursive: true, force: true });
            await browser.close();
            return { file: path.join(out, name + '.webm'), seconds: (Date.now() - started) / 1000 };
        },
    };
    return t;
}

module.exports = { open, wait };
