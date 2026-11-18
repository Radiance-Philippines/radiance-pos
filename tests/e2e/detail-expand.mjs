// Reports > Every transaction in detail: an opened sale's items stay open. A committed Playwright check; run it on ribs02:
//   BASE=http://127.0.0.1:PORT/<shop> USER_NAME=admin PASS=... CHROME=<chrome-headless-shell> PW=<playwright-core dir> \
//     node tests/e2e/detail-expand.mjs
// Passes when a sale's "+" opens its items and they are still open (a) well after the click (the boost navigator used to
// re-fetch the page for the "+" link's href="#" and swap the report back with every sale closed), (b) after the report
// reloaded its rows (what a live event or a saved sale triggers) and (c) after a click elsewhere on the page.
const { chromium } = await import((process.env.PW || 'playwright-core') + '/index.mjs').catch(() => import('playwright-core'));
const base = process.env.BASE;
const browser = await chromium.launch({ executablePath: process.env.CHROME });
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
let failed = 0;
const check = (name, ok) => { console.log((ok ? 'ok   ' : 'FAIL ') + name); if (!ok) { failed++; } };

await page.goto(base + '/login', { waitUntil: 'networkidle' });
await page.fill('input[name=username]', process.env.USER_NAME || 'admin');
await page.fill('input[name=password]', process.env.PASS);
await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.click('button[type=submit], input[type=submit]')]);
await page.goto(base + (process.env.REPORT || '/reports/detailed_sales/2026-11-13/2026-11-18/complete/all/0'), { waitUntil: 'networkidle' });

const icon = page.locator('[data-rpos-report-detail]').first();
const target = await icon.getAttribute('aria-controls');
const open = (id) => page.evaluate((i) => { var d = document.getElementById(i); return !!d && !d.hidden; }, id);
const settle = () => page.waitForTimeout(1500);

await icon.click();
check("a click opens the sale's items", await open(target));
await settle();
check('...and they are still open 1.5 s later (the page was not re-fetched)', await open(target));

// the report reloads its rows (a live event or a saved sale does this): the open sale is open again after
await page.evaluate(() => document.dispatchEvent(new CustomEvent('rpos-table-refresh')));
await page.waitForTimeout(2500);
check('still open after the report reloaded its rows', await open(target));

await page.mouse.click(5, 5);
await settle();
check('still open after a click elsewhere', await open(target));

const second = page.locator('[data-rpos-report-detail]').nth(1);
if (await second.count()) {
    const other = await second.getAttribute('aria-controls');
    await second.click();
    await settle();
    check('a second sale opens and the first stays open', (await open(other)) && (await open(target)));
}
check('no script error', errors.length === 0);
await browser.close();
process.exit(failed ? 1 : 0);
