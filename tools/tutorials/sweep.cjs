#!/usr/bin/env node
/*
 * A read-only sweep of every screen a person can reach (#151; owner, 2026-10-28: "you are not doing a full sweep /
 * probe in the screens"): signed in as one person, it goes through every page of the shop it can link to (the menu,
 * the top bar, the footer, each page's own links and tabs), opens every dialog once (a row's actions on the first
 * row only), and writes what each screen offers: its headings, controls, the messages it shows (empty lists, notes,
 * errors), the disabled controls, a screenshot. Nothing changes: every request that is not a GET (but signing in) is
 * blocked, and no link to log out, delete, remove, cancel or void is followed.
 *   SWEEP_BASE=http://127.0.0.1:8097/tutorial-en2/ SWEEP_USER=admin SWEEP_PASS=... \
 *     node tools/tutorials/sweep.cjs <playwright-core dir> <out dir>
 * Out: <out>/sweep.json, <out>/sweep.md, <out>/shots/<n>.jpg
 */
const fs = require('fs');
const path = require('path');

const [pw, out] = process.argv.slice(2);
if (!pw || !out) {
    console.error('usage: sweep.cjs <playwright-core dir> <out dir>');
    process.exit(2);
}
const playwright = require(path.resolve(pw));
const base = process.env.SWEEP_BASE || 'http://127.0.0.1:8097/tutorial-en2/';
const user = process.env.SWEEP_USER || 'admin';
const pass = process.env.SWEEP_PASS || 'tutorial-pw';
const LIMIT = Number(process.env.SWEEP_LIMIT || 400);
const SKIP = /logout|delete|remove|cancel|void|\/file\/|\.csv|export|download|sso\/|support|live$|pay_qr|stop_view|leave/i;

// one visit per kind of address: digits in the path are one id
const shape = (url) => {
    const u = new URL(url);
    return u.pathname.replace(/\/\d+(?=\/|$)/g, '/:id').replace(/\/\d{4}-\d{2}-\d{2}/g, '/:day') + (u.search ? '?' + [...new URLSearchParams(u.search).keys()].sort((a, b) => (a < b ? -1 : a > b ? 1 : 0)).join('&') : '');
};

(async () => {
    fs.mkdirSync(path.join(out, 'shots'), { recursive: true });
    const browser = await playwright.chromium.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', args: ['--no-sandbox'] });
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    let signedIn = false;
    await ctx.route('**/*', (route) => {
        const req = route.request();
        if (/\/live$/.test(new URL(req.url()).pathname)) { return route.abort(); }
        if (req.method() !== 'GET' && !(!signedIn && /login\/submit$/.test(req.url()))) { return route.abort(); }
        return route.continue();
    });
    const page = await ctx.newPage();
    page.on('dialog', (d) => d.dismiss().catch(() => {}));
    await page.goto(base + 'login');
    await page.fill('input[name=username]', user);
    await page.fill('input[name=password]', pass);
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    signedIn = true;

    const screens = [];
    const seen = new Set();
    const seenDialogs = new Set();
    const queue = [base + 'home'];
    let shot = 0;

    const read = (scope) => page.evaluate((sel) => {
        const root = document.querySelector(sel);
        if (!root) { return null; }
        const vis = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };
        const words = (el) => (el.innerText || el.value || el.getAttribute('aria-label') || el.title || el.getAttribute('placeholder') || '').replace(/\s+/g, ' ').trim().slice(0, 70);
        const inTop = (el) => !!el.closest('.radiance-header, header.rpos-top, #rpos-topbar, nav.rpos-menu, #footer, .rpos-support-bar');
        const controls = [];
        root.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, [role=tab], [role=switch]').forEach((el) => {
            if (!vis(el) || (sel === 'body' && inTop(el))) { return; }
            controls.push({
                tag: el.tagName.toLowerCase(), id: el.id || '', name: el.getAttribute('name') || '', words: words(el),
                href: el.tagName === 'A' ? (el.getAttribute('href') || '') : '', hx: el.getAttribute('hx-get') || el.getAttribute('hx-post') || '',
                dialog: el.hasAttribute('data-rpos-dialog') || el.classList.contains('modal-dlg'), disabled: el.disabled || el.getAttribute('aria-disabled') === 'true',
                title: el.title || '',
            });
        });
        const headings = [...root.querySelectorAll('h1, h2, h3, legend, .rpos-tab, [role=tab]')].filter(vis).map(words).filter(Boolean).slice(0, 30);
        const notes = [...root.querySelectorAll('.tw-alert, [role=alert], [role=status], .rpos-note, .help-block, .no-records, .rpos-none, [class*="-none"], [class*="empty"], .bootstrap-table .no-records-found, td[colspan]')]
            .filter(vis).map(words).filter((w) => w.length > 3).slice(0, 25);
        // every link to follow, the menu, top bar and footer's too (they are left out of the controls only)
        const links = [...root.querySelectorAll('a[href], a[hx-get], button[hx-get]:not([data-rpos-dialog]):not(.modal-dlg)')]
            .map((el) => el.getAttribute('href') && el.getAttribute('href') !== '#' ? el.getAttribute('href') : (el.tagName === 'A' ? el.getAttribute('hx-get') || '' : ''))
            .filter(Boolean);
        return { title: document.title, headings, controls, notes, links };
    }, scope);

    while (queue.length && screens.length < LIMIT) {
        const url = queue.shift();
        const key = shape(url);
        if (seen.has(key)) { continue; }
        seen.add(key);
        let status = 0;
        try {
            const res = await page.goto(url, { waitUntil: 'load', timeout: 20000 });
            status = res ? res.status() : 0;
            await page.waitForTimeout(900);
        } catch (e) {
            screens.push({ url, key, status: 'error: ' + e.message.split('\n')[0] });
            continue;
        }
        if (!page.url().startsWith(base)) { continue; }
        const info = (await read('body')) || {};
        const n = ++shot;
        await page.screenshot({ path: path.join(out, 'shots', n + '.jpg'), type: 'jpeg', quality: 45 }).catch(() => {});
        const screen = { n, url: page.url().replace(base, ''), key, status, ...info, links: undefined, dialogs: [] };
        // the page's own links, to visit next
        for (const target0 of info.links || []) {
            for (const target of [target0]) {
                if (!target || target.startsWith('#') || target.startsWith('javascript')) { continue; }
                let abs;
                try { abs = new URL(target, page.url()).href; } catch (e) { continue; }
                if (abs.startsWith(base) && !SKIP.test(abs) && !seen.has(shape(abs))) { queue.push(abs.split('#')[0]); }
            }
        }
        // every dialog it opens, once per kind
        const openers = await page.$$('[data-rpos-dialog][hx-get], .modal-dlg[hx-get]');
        for (const el of openers) {
            const hx = await el.getAttribute('hx-get').catch(() => '');
            if (!hx || SKIP.test(hx)) { continue; }
            const dkey = shape(new URL(hx, page.url()).href);
            if (seenDialogs.has(dkey)) { continue; }
            seenDialogs.add(dkey);
            const words = ((await el.innerText().catch(() => '')) || (await el.getAttribute('title').catch(() => '')) || '').replace(/\s+/g, ' ').trim().slice(0, 60);
            try {
                if (!(await el.isVisible())) { continue; }
                await el.click({ timeout: 4000 });
                await page.waitForSelector('#rpos-dialog[open] #rpos-dialog-message > *', { timeout: 8000 });
                await page.waitForTimeout(700);
                const d = (await read('#rpos-dialog')) || {};
                const dn = ++shot;
                await page.screenshot({ path: path.join(out, 'shots', dn + '.jpg'), type: 'jpeg', quality: 45 }).catch(() => {});
                screen.dialogs.push({ n: dn, opener: words, hx: hx.replace(base, ''), title: (await page.locator('#rpos-dialog .modal-title, #rpos-dialog h4, #rpos-dialog h2').first().innerText().catch(() => '')).trim(), ...d, title_doc: undefined });
            } catch (e) {
                screen.dialogs.push({ opener: words, hx: hx.replace(base, ''), error: e.message.split('\n')[0] });
            }
            await page.keyboard.press('Escape').catch(() => {});
            await page.waitForTimeout(500);
            if (!page.url().startsWith(base)) { await page.goto(url, { waitUntil: 'load' }).catch(() => {}); }
        }
        screens.push(screen);
        process.stdout.write(screen.n + ' ' + screen.url + ' (' + screen.dialogs.length + ' dialogs)\n');
    }
    fs.writeFileSync(path.join(out, 'sweep.json'), JSON.stringify({ base, user, screens }, null, 1));
    // a readable list, screen by screen
    const md = ['# Sweep of ' + base + ' as ' + user, ''];
    for (const s of screens) {
        md.push('## ' + s.url + ' — ' + (s.title || '') + ' [' + s.status + ']');
        if (s.headings && s.headings.length) { md.push('Headings: ' + s.headings.join(' · ')); }
        if (s.notes && s.notes.length) { md.push('Notes: ' + s.notes.map((x) => '"' + x + '"').join(' · ')); }
        const ctl = (s.controls || []).filter((c) => c.words).map((c) => (c.disabled ? '~~' : '') + c.words + (c.disabled ? '~~' : '') + (c.dialog ? ' [dialog]' : ''));
        if (ctl.length) { md.push('Controls: ' + [...new Set(ctl)].slice(0, 60).join(' · ')); }
        for (const d of s.dialogs || []) {
            md.push('- Dialog "' + (d.opener || '') + '" (' + d.hx + ')' + (d.error ? ' ERROR ' + d.error : ''));
            if (d.notes && d.notes.length) { md.push('  Notes: ' + d.notes.map((x) => '"' + x + '"').join(' · ')); }
            const dc = (d.controls || []).filter((c) => c.words).map((c) => (c.disabled ? '~~' : '') + c.words + (c.disabled ? '~~' : ''));
            if (dc.length) { md.push('  Controls: ' + [...new Set(dc)].slice(0, 40).join(' · ')); }
        }
        md.push('');
    }
    fs.writeFileSync(path.join(out, 'sweep.md'), md.join('\n'));
    console.log('screens: ' + screens.length + ', dialogs: ' + screens.reduce((a, s) => a + (s.dialogs ? s.dialogs.length : 0), 0));
    await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
