#!/usr/bin/env node
/*
 * Record the tutorials (#103): node tools/tutorials/record.cjs <playwright-core dir> <out dir> [clip ...]
 * On the local tutorial shop (README.md): signs in once (not recorded), makes this browser the shop's BIR machine, then
 * records each clip (tools/tutorials/clips/<name>.cjs) as <out>/<name>.webm (<name>.en.webm in English, TUTORIAL_LANG=en). encode.sh turns them into the MP4s and
 * posters the POS shows (public/images/tutorials).
 */
const fs = require('fs');
const path = require('path');
const kit = require('./kit.cjs');

const [pw, out, ...only] = process.argv.slice(2);
if (!pw || !out) {
    console.error('usage: record.cjs <playwright-core dir> <out dir> [clip ...]');
    process.exit(2);
}
const playwright = require(path.resolve(pw));
const base = process.env.TUTORIAL_BASE || 'http://127.0.0.1:8097/tutorial/';
const user = process.env.TUTORIAL_USER || 'admin';
const pass = process.env.TUTORIAL_PASS || 'tutorial-pw';
// the language Sinag speaks (#142): tl (Taglish, <name>.webm) or en (English, <name>.en.webm, on an English shop)
const lang = process.env.TUTORIAL_LANG === 'en' ? 'en' : 'tl';

(async () => {
    fs.mkdirSync(out, { recursive: true });
    const state = path.join(out, '.state.json');
    // the sign-in and the device's BIR machine, before any recording
    const browser = await playwright.chromium.launch({ executablePath: process.env.CHROME || '/usr/bin/google-chrome', args: ['--no-sandbox'] });
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 720 } });
    const page = await ctx.newPage();
    const signIn = async (who) => {
        await page.goto(base + 'login');
        await page.fill('input[name=username]', who);
        await page.fill('input[name=password]', pass);
        await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
        await page.goto(base + 'home');
        return page.locator('meta[name="csrf-token"]').getAttribute('content');
    };
    // the device's BIR machine needs Settings: a clip recorded as a cashier (TUTORIAL_USER=ana) has it set by the
    // owner first (TUTORIAL_MACHINE_USER=admin), who then signs out (the machine is the device's, not the person's)
    const setter = process.env.TUTORIAL_MACHINE_USER || user;
    let token = await signIn(setter);
    const machine = await page.request.post(base + 'config/use_machine/1', { headers: { 'X-CSRF-Token': token, 'HX-Request': 'true' } });
    console.log('device -> machine 1:', machine.status());
    if (setter !== user) {
        await page.request.post(base + 'login/logout', { headers: { 'X-CSRF-Token': token }, form: { csrf_token: token } });
        token = await signIn(user);
    }
    await ctx.storageState({ path: state });
    await browser.close();

    const dir = path.join(__dirname, 'clips');
    const clips = fs.readdirSync(dir).filter((f) => f.endsWith('.cjs')).map((f) => f.slice(0, -4)).filter((n) => only.length === 0 || only.includes(n));
    for (const name of clips) {
        const clip = require(path.join(dir, name + '.cjs'));
        const t = await kit.open({ playwright, base, state, out, name: lang === 'tl' ? name : name + '.' + lang, lang });
        try {
            await clip.run(t);
        } catch (e) {
            const where = (e.stack || '').split('\n').find((l) => l.includes('/clips/')) || '';
            console.error(name + ': ' + e.message.split('\n')[0] + (where ? ' (' + where.trim().replace(/^at /, '').replace(/.*\/clips\//, 'clips/') + ')' : ''));
        }
        const done = await t.close();
        console.log(name + ': ' + done.file + ' (' + done.seconds.toFixed(1) + ' s)');
    }
})().catch((e) => { console.error(e); process.exit(1); });
