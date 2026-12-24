// The date range field's two-click pick (ts/rpos-table.ts), in jsdom: a first click on a day sets the start, the
// second the end, and the boxes, Apply and the hidden start_date / end_date say the same range.
//   npm run test:daterange     (builds public/js first; node tests/daterange/daterange.test.mjs alone needs it built)
// Owner, 2026-12-24: "pinipili ko yung November 11 ... pagkapili ko ng end date, November 30, pati yung start date nagbabago".
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const dir = path.dirname(fileURLToPath(import.meta.url));
const script = fs.readFileSync(path.join(dir, '../../public/js/rpos-table.js'), 'utf8');
let passed = 0;
const check = (name, fn) => {
    try { fn(); passed++; } catch (e) { console.error('FAIL ' + name + '\n' + e.message); process.exitCode = 1; }
};

/** A page with one date range field; the browser's own hover (pointerover) is sent the way a mouse sends it */
const page = (time) => {
    const widget = execFileSync('php', [path.join(dir, 'render.php'), time ? 'time' : ''], { encoding: 'utf8' });
    const dom = new JSDOM('<!doctype html><body><form>' + widget + '</form></body>', { runScripts: 'outside-only', pretendToBeVisual: true });
    const w = dom.window;
    w.matchMedia = () => ({ matches: false, addEventListener() {}, addListener() {} });
    w.rposPage = () => {};
    w.eval(script);
    const d = w.document;
    const field = d.querySelector('[data-rpos-daterange]');
    const sent = [];
    d.addEventListener('change', (e) => { if (e.target.matches('[data-rpos-start]')) { sent.push([e.target.value, d.querySelector('[data-rpos-end]').value]); } });
    const click = (el) => el.dispatchEvent(new w.MouseEvent('click', { bubbles: true }));
    const hover = (el) => {
        const e = new w.MouseEvent('pointerover', { bubbles: true });
        Object.defineProperty(e, 'pointerType', { value: 'mouse' });
        el.dispatchEvent(e);
    };
    const day = (date) => field.querySelector('.calendar.left td[data-date="' + date + '"]');
    // a click on a day: the mouse is on it first, and still on the redrawn day after
    const pick = (date) => { hover(day(date)); click(day(date)); hover(day(date)); };
    const box = (side) => field.querySelector('[data-rpos-box="' + side + '"]').value;
    // the field opens as the pages open it (the reports page: its own toggle; a list: rpos-table's dropdowns)
    field.classList.add('open');
    click(field.querySelector('[data-toggle="dropdown"]'));
    field.classList.add('open');
    return { w, field, sent, pick, box, click };
};

const settle = (w) => new Promise((resolve) => w.setTimeout(resolve, 5));

const run = async () => {
    {
        const p = page(false);
        await settle(p.w);
        p.pick('2026-11-11');
        check('the first click sets the start', () => assert.equal(p.box('left'), '11/11/2026'));
        p.pick('2026-11-30');
        check('the second click sets the end and the start stays', () => {
            assert.equal(p.box('left'), '11/11/2026');
            assert.equal(p.box('right'), '11/30/2026');
        });
        p.click(p.field.querySelector('[data-rpos-apply]'));
        check('Apply sends the range picked', () => assert.deepEqual(p.sent, [['2026-11-11', '2026-11-30']]));
        check('the field shows the range picked', () => assert.equal(p.field.querySelector('#daterangepicker').value, '11/11/2026 - 11/30/2026'));
    }
    {
        const p = page(true);
        await settle(p.w);
        p.pick('2026-11-11');
        p.pick('2026-11-30');
        check('date and time: the end day runs to 11:59:59 PM, the start from 12:00:00 AM', () => {
            assert.equal(p.box('left'), '11/11/2026 12:00:00 AM');
            assert.equal(p.box('right'), '11/30/2026 11:59:59 PM');
        });
        p.click(p.field.querySelector('[data-rpos-apply]'));
        check('date and time: Apply sends the whole last day', () => assert.deepEqual(p.sent, [['2026-11-11 00:00:00', '2026-11-30 23:59:59']]));
    }
    console.log(passed + ' passed' + (process.exitCode ? ', some FAILED' : ''));
};
run();
