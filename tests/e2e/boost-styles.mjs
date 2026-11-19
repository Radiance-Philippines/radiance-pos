// A swapped page looks exactly like a whole page load of it (#431; ts/rpos-boost.ts). A committed Playwright check; run it on
// ribs02, from the repo (the compiled public/js must be there: tools/build-js.sh):
//   CHROME=<chrome-headless-shell> PW=<playwright-core dir> [SHOTS=<dir>] node tests/e2e/boost-styles.mjs
// It builds a throwaway shop under dev/tenants (as tests/BoostTest.php does), serves it with php -S, signs in and, for each
// scenario (a normal network; slow 3G with a CPU 4x slower; every page stylesheet 4 s late; one page stylesheet failing),
// loads a page whole and swaps to another one by a click on a link, as Sinag's menu does. At the moment the new page shows,
// the computed style of every element in #rpos-page is compared with a whole page load of the same address (elements that
// differ between two whole loads of it, a clock or a counter, are left out). It also walks Home > Tutorials > Help > Reports >
// Items > Settings and back and forward again. Fails (exit 1) on any difference, a console error, or a page left unstyled.
// With BASE=http://127.0.0.1:PORT/<shop> USER_NAME=.. PASS=.. it checks a running shop instead (read-only: only GETs).
import { spawn, execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { createServer } from 'node:net';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const { chromium } = (await import(process.env.PW ? process.env.PW + '/index.js' : 'playwright-core')).default;
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const shots = process.env.SHOTS || '';
if (shots) { mkdirSync(shots, { recursive: true }); }

// ------------------------------------------------------------------ a shop to look at
let base = process.env.BASE || '';
let user = process.env.USER_NAME || 'manager';
let pass = process.env.PASS || 'manager-password';
let server = null;
let tenant = '';
if (!base) {
    const slug = 'rpos-boost-styles-' + Math.random().toString(16).slice(2, 8);
    tenant = path.join(root, 'dev/tenants', slug);
    const port = await new Promise((ok) => { const s = createServer().listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => ok(p)); }); });
    execFileSync('php', ['-r', `
        require ${JSON.stringify(root + '/tools/new-shop.php')};
        mkdir(${JSON.stringify(tenant)}, 0700, true);
        file_put_contents(${JSON.stringify(tenant + '/.env')}, "BASE_URL=http://127.0.0.1:${port}/${slug}/\\nENV=local\\nDB_DRIVER=sqlite\\n");
        rpos_new_shop_build(${JSON.stringify(tenant + '/pos.sqlite')}, ['company' => 'Boost Styles', 'address' => 'Lipa City', 'phone' => '0917 123 4567', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], ${JSON.stringify(root)});
    `], { stdio: 'inherit' });
    server = spawn('php', ['-S', '127.0.0.1:' + port, root + '/dev/router.php'], { stdio: 'ignore', env: { ...process.env, PHP_CLI_SERVER_WORKERS: '6' } });
    base = `http://127.0.0.1:${port}/${slug}`;
    for (let i = 0; i < 100; i++) { try { await fetch(base + '/login'); break; } catch (e) { await new Promise((r) => setTimeout(r, 100)); } }
}
const cleanup = async (code) => {
    if (server) { server.kill(); }
    if (tenant) { execFileSync('rm', ['-rf', tenant]); }
    process.exit(code);
};

// ------------------------------------------------------------------ the pages
const PAGES = ['home', 'tutorials', 'help', 'reports', 'items', 'config/tab/general'];
const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;
const check = (name, ok, more) => { console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok || !more ? '' : '\n       ' + more)); if (!ok) { failed++; } };

const PROPS = ['display', 'position', 'color', 'background-color', 'background-image', 'font-family', 'font-size', 'font-weight', 'line-height',
    'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
    'border-top-width', 'border-top-style', 'border-radius', 'list-style-type', 'text-decoration-line', 'flex-direction', 'grid-template-columns',
    'width', 'height', 'visibility', 'opacity', 'overflow-x'];
// one entry per element of the page part: where it is and what it computes to
const fingerprint = (page) => page.evaluate((props) => {
    if (!document.getElementById('frozen')) {
        const s = document.createElement('style');
        s.id = 'frozen';
        s.textContent = '*,*::before,*::after{animation:none!important;transition:none!important}';
        document.head.appendChild(s);
    }
    const out = [];
    const seen = {};
    document.querySelectorAll('#rpos-page, #rpos-page *').forEach((el) => {
        if (/^(SCRIPT|STYLE|LINK|META|SVG|PATH|TITLE)$/i.test(el.tagName) || el.closest('svg')) { return; }
        const key = el.tagName + (el.id ? '#' + el.id : '') + '.' + String(el.getAttribute('class') || '').split(/\s+/).sort().join('.');
        seen[key] = (seen[key] || 0) + 1;
        const cs = getComputedStyle(el);
        out.push([key + '~' + seen[key], props.map((p) => cs.getPropertyValue(p))]);
    });
    return out;
}, PROPS);
// the stylesheets the page has, by file name (a whole page load of it is the reference)
const sheetsOf = (page) => page.evaluate(() => [...new Set([...document.styleSheets].map((x) => x.href).filter(Boolean).map((h) => h.replace(/\?.*$/, '').replace(/^.*\/css\//, '')))].sort());
const diff = (a, b, skip) => {
    const mine = new Map(b);
    const bad = [];
    for (const [key, v] of a) {
        if (skip.has(key) || !mine.has(key)) { continue; }
        const was = mine.get(key);
        const props = PROPS.filter((p, i) => was[i] !== v[i]).map((p) => p + ' ' + was[PROPS.indexOf(p)] + ' <> ' + v[PROPS.indexOf(p)]);
        if (props.length) { bad.push(key + ' [' + props.slice(0, 6).join(', ') + ']'); }
    }
    for (const [key] of a) { if (!skip.has(key) && !mine.has(key)) { bad.push(key + ' (missing)'); } }
    return bad;
};

// no animation or transition anywhere, from the first paint of every page (whole or swapped), so a style is compared at its end
const FREEZE = () => {
    const add = () => {
        if (document.getElementById('frozen') || !document.head) { return; }
        const s = document.createElement('style');
        s.id = 'frozen';
        s.textContent = '*,*::before,*::after{animation:none!important;transition:none!important}';
        document.head.appendChild(s);
    };
    document.addEventListener('DOMContentLoaded', add);
    add();
};
const signIn = async (page) => {
    await page.goto(base + '/login', { waitUntil: 'load' });
    await page.fill('input[name=username]', user);
    await page.fill('input[name=password]', pass);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button[type=submit], input[type=submit]')]);
};
const settled = async (page) => { await page.waitForLoadState('load').catch(() => {}); await page.waitForTimeout(600); };

// the whole page load of each address: the reference (twice, so what moves by itself is known and left out)
const reference = {};
{
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await ctx.addInitScript(FREEZE);
    const page = await ctx.newPage();
    await signIn(page);
    for (const p of PAGES) {
        await page.goto(base + '/' + p, { waitUntil: 'load' });
        await settled(page);
        const one = await fingerprint(page);
        await page.goto(base + '/' + p, { waitUntil: 'load' });
        await settled(page);
        const two = await fingerprint(page);
        const skip = new Set(diff(one, two, new Set()).map((k) => k.replace(' (missing)', '').replace(/ \[.*$/, '')));
        if (shots) { await page.screenshot({ path: path.join(shots, 'whole-' + p.replace(/\W/g, '-') + '.png') }); }
        reference[p] = { fp: two, skip, title: await page.title(), sheets: await sheetsOf(page) };
    }
    await ctx.close();
}

// ------------------------------------------------------------------ the scenarios
const SCENARIOS = {
    'a normal network': {},
    'slow 3G, CPU 4x slower': { slow: true },
    'every page stylesheet 4 s late': { late: 4000 },
    'a page stylesheet fails once': { fail: true },
};
const pageCss = /\/css\/(rpos-(tutorials|help|reports|office|ewallet|vat-exempt)|[a-z-]+)\.css/;
const LAYOUT_CSS = /\/css\/(radiance-base|rpos-(icons|layout|table|forms|home|module-icons|footer|motion|sinag|sinag-motion|toast|chat|cert|iam-ban|notices|badge|dark|update|topbar|boost|loading|clock|demo|access-key)|tailwind|widgets|lib\/daterangepicker)\.css/;

const open = async (name, opts) => {
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await ctx.addInitScript(FREEZE);
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) { errors.push(m.text()); } });
    await signIn(page);
    return { ctx, page, errors };
};
const throttle = async (ctx, page) => {
    const cdp = await ctx.newCDPSession(page);
    await cdp.send('Network.enable');
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 400, downloadThroughput: (400 * 1024) / 8, uploadThroughput: (400 * 1024) / 8 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    return cdp;
};
const unthrottle = async (cdp) => {
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 1 });
};
const routes = async (page, opts) => {
    let failedOnce = false;
    await page.route(pageCss, async (route) => {
        const url = route.request().url();
        if (LAYOUT_CSS.test(url)) { return route.continue(); }
        if (opts.fail && !failedOnce) { failedOnce = true; return route.abort('failed'); }
        if (opts.late) { await new Promise((r) => setTimeout(r, opts.late)); }
        return route.continue();
    });
};
// the new page has shown and its scripts have started (rpos:page, at the end of a swap; what a whole page has by the time it
// is first seen), or the browser loaded a whole page instead (the fallback; then the load itself)
const shown = async (page) => {
    await page.waitForFunction(() => window.__ready === true || window.__before === undefined, null, { timeout: 60000, polling: 10 });
    await page.waitForLoadState('load').catch(() => {});
    // images the page asks for (a slow line is later with them; that is the image, not a style)
    await page.waitForFunction(() => [...document.images].every((i) => i.complete), null, { timeout: 30000 }).catch(() => {});
    await page.waitForTimeout(1000); // panels a page loads by itself (htmx)
};
// a click on a link to the page, as the menu's links are
const go = async (page, to) => {
    await page.evaluate((href) => {
        window.__before = document.getElementById('rpos-page'); window.__ready = false; window.__pending = null; document.addEventListener('rpos:page', () => { window.__pending = [...document.querySelectorAll('link[rel=stylesheet]')].filter((l) => !l.sheet).map((l) => l.href); window.__ready = true; }, { once: true });
        const a = document.createElement('a');
        a.href = href;
        a.textContent = 'go';
        document.body.appendChild(a);
        a.click();
        a.remove();
    }, base + '/' + to);
    await shown(page);
};
const compare = async (label, page, to, errors) => {
    if (process.env.DUMP) {
        console.log(label, JSON.stringify(await page.evaluate((sel) => {
            const el = document.querySelector(sel);
            if (!el) { return null; }
            const cs = getComputedStyle(el);
            const up = [];
            for (let e = el; e && e !== document.documentElement; e = e.parentElement) { up.push(e.tagName + '#' + e.id + '.' + e.className + ' w=' + e.getBoundingClientRect().width + ' mw=' + getComputedStyle(e).maxWidth + ' ml=' + getComputedStyle(e).marginLeft + ' disp=' + getComputedStyle(e).display); }
            return { up, sheets: [...document.styleSheets].map((x) => (x.href || 'inline').replace(/^.*\/css\//, '')) };
        }, process.env.DUMP)));
    }
    const ref = reference[to];
    // 1. what the page had the moment it showed: every stylesheet loaded (a swap never shows a page its styles have not reached)
    const pending = await page.evaluate(() => window.__pending);
    check(label + ': no stylesheet still loading when it showed', !pending || pending.length === 0, String(pending));
    // 2. the same stylesheets as a whole page load of it: none missing, none left over from the page before
    const sheets = await sheetsOf(page);
    check(label + ': the same stylesheets as a whole page load', JSON.stringify(sheets) === JSON.stringify(ref.sheets), 'whole: ' + ref.sheets.join(',') + ' | swapped: ' + sheets.join(','));
    // 3. the computed style of every element; one look again after a moment for what a page's own motion or panels settle
    let bad = diff(ref.fp, await fingerprint(page), ref.skip);
    if (bad.length) { await page.waitForTimeout(1500); bad = diff(ref.fp, await fingerprint(page), ref.skip); }
    check(label, bad.length === 0, bad.length + ' elements differ from a whole page load, first: ' + bad.slice(0, 4).join(' ; '));
    return bad.length;
};

for (const [scenario, opts] of Object.entries(SCENARIOS)) {
    if (process.env.ONLY && !scenario.includes(process.env.ONLY)) { continue; }
    // 1. every page left by a swap to every other, from a whole page load of the first
    for (const from of PAGES) {
        for (const to of PAGES) {
            if (from === to || (process.env.FROM && from !== process.env.FROM)) { continue; }
            const { ctx, page, errors } = await open(scenario, opts);
            await page.goto(base + '/' + from, { waitUntil: 'load' });
            await settled(page);
            let cdp = null;
            if (opts.slow) { cdp = await throttle(ctx, page); }
            await routes(page, opts);
            await go(page, to);
            const bad = await compare(`${scenario}: ${from} > ${to}`, page, to, errors);
            if (bad && shots) { await page.screenshot({ path: path.join(shots, `FAIL-${scenario.replace(/\W+/g, '-')}-${from.replace(/\W/g, '-')}-to-${to.replace(/\W/g, '-')}.png`) }); }
            if (cdp) { await unthrottle(cdp); }
            await settled(page);
            check(`${scenario}: ${from} > ${to}: no script error`, errors.length === 0, errors.join(' ; '));
            await ctx.close();
        }
    }
    if (process.env.FROM && process.env.FROM !== "walk") { continue; }
    // 2. a walk, then Back and Forward through it
    const { ctx, page, errors } = await open(scenario, opts);
    await page.goto(base + '/' + PAGES[0], { waitUntil: 'load' });
    await settled(page);
    let cdp = null;
    if (opts.slow) { cdp = await throttle(ctx, page); }
    await routes(page, opts);
    for (let i = 1; i < PAGES.length; i++) {
        await go(page, PAGES[i]);
        await compare(`${scenario}: walk to ${PAGES[i]}`, page, PAGES[i], errors);
    }
    for (let i = PAGES.length - 2; i >= 0; i--) {
        await page.evaluate(() => { window.__before = document.getElementById('rpos-page'); window.__ready = false; window.__pending = null; document.addEventListener('rpos:page', () => { window.__pending = [...document.querySelectorAll('link[rel=stylesheet]')].filter((l) => !l.sheet).map((l) => l.href); window.__ready = true; }, { once: true }); });
        await page.goBack({ waitUntil: 'commit' }).catch(() => {});
        await shown(page);
        await compare(`${scenario}: Back to ${PAGES[i]}`, page, PAGES[i], errors);
    }
    for (let i = 1; i < PAGES.length; i++) {
        await page.evaluate(() => { window.__before = document.getElementById('rpos-page'); window.__ready = false; window.__pending = null; document.addEventListener('rpos:page', () => { window.__pending = [...document.querySelectorAll('link[rel=stylesheet]')].filter((l) => !l.sheet).map((l) => l.href); window.__ready = true; }, { once: true }); });
        await page.goForward({ waitUntil: 'commit' }).catch(() => {});
        await shown(page);
        await compare(`${scenario}: Forward to ${PAGES[i]}`, page, PAGES[i], errors);
    }
    if (cdp) { await unthrottle(cdp); }
    check(`${scenario}: the walk has no script error`, errors.length === 0, errors.join(' ; '));
    await ctx.close();
}

// ------------------------------------------------------------------ sizes, for the owner to look at
if (shots) {
    for (const [label, vp] of [['laptop', { width: 1920, height: 1080 }], ['tablet', { width: 820, height: 1180 }], ['phone', { width: 390, height: 844 }]]) {
        const ctx = await browser.newContext({ viewport: vp });
        const page = await ctx.newPage();
        await signIn(page);
        await page.goto(base + '/home', { waitUntil: 'load' });
        await settled(page);
        await go(page, 'tutorials');
        await settled(page);
        await page.screenshot({ path: path.join(shots, `swapped-tutorials-${label}.png`) });
        await ctx.close();
    }
}

await browser.close();
console.log(failed ? `FAILED: ${failed}` : 'all swapped pages look like a whole page load');
await cleanup(failed ? 1 : 0);
