// Unit checks of the ESC/POS reference encoder's fixed rules (#383, docs/PRINTERS.md), and its pinned vectors.
//   npm run test:escpos        (builds public/js first; node tests/escpos/escpos.test.mjs alone needs it built)
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { load, hex } from '../../tools/escpos-vectors.mjs';

const escpos = load();
const dir = path.dirname(fileURLToPath(import.meta.url));
let passed = 0;
const check = (name, fn) => {
    try { fn(); passed++; } catch (e) { console.error('FAIL ' + name + '\n' + e.message); process.exitCode = 1; }
};

const cell = (text, o = {}) => [Array.isArray(text) ? text : [[text, o.bold ? 1 : 0]], o.span || 1, o.align || 'l', o.size || 100, o.above || '', o.below || '', ''];
const line = (text, o) => ['L', cell(text, o)];
const row = (table, ...cells) => ['R', table, cells, ''];
const enc = (blocks, o = {}) => escpos.encode(blocks, { paper: 58, cut: true, ...o });
const START = '1b40' + '1b7400', END = '1b6404' + '1d5601';
/** The printed lines of a text-only receipt: the controls (bold, size) taken out */
const lines = (bytes) => {
    const s = Buffer.from(bytes).toString('latin1');
    const body = s.slice(5, s.length - 3 - 3);
    return body.replace(/\x1bE[\x00\x01]/g, '').replace(/\x1d![\x00\x11]/g, '').split('\n').slice(0, -1);
};
const body = (bytes) => hex(bytes).slice(START.length, hex(bytes).length - END.length);

check('start and end bytes, cut on', () => {
    const h = hex(enc([line('x')]));
    assert.ok(h.startsWith(START));
    assert.ok(h.endsWith('78' + '0a' + END));
});
check('cut off leaves out GS V', () => {
    const h = hex(enc([line('x')], { cut: false }));
    assert.ok(h.endsWith('780a1b6404'));
});
check('CP437: n-tilde, E-acute, N-tilde', () => {
    assert.equal(body(enc([line('ñÑé')])), 'a4a582' + '0a');
});
check('NFC: n + combining tilde is one n-tilde', () => {
    assert.equal(body(enc([line('ñ')])), 'a4' + '0a');
});
check('peso sign is P; U+00A0 a space; dashes and curly quotes ASCII; the rest ?', () => {
    assert.equal(body(enc([line('₱ –—‘’“”€😀')])), Buffer.from('P --\'\'""??').toString('hex') + '0a');
});
check('a bullet is a star', () => {
    assert.equal(body(enc([line('09\u2022\u2022 8805')])), Buffer.from('09** 8805').toString('hex') + '0a');
});
check('bold runs: ESC E 1 ... ESC E 0', () => {
    assert.equal(body(enc([line([['a', 0], ['B', 1], ['c', 0]])])), '61' + '1b4501' + '42' + '1b4500' + '63' + '0a');
});
check('a line that ends bold switches bold off before the line feed', () => {
    assert.equal(body(enc([line([['B', 1]])])), '1b4501' + '42' + '1b4500' + '0a');
});
check('size 150 or more: GS ! 0x11, the line is half as wide, GS ! 0x00 after the line feed', () => {
    const b = enc([line('a'.repeat(20), { size: 150 })]);
    assert.equal(body(b), '1d2111' + '61'.repeat(16) + '0a' + '1d2100' + '1d2111' + '61'.repeat(4) + '0a' + '1d2100');
});
check('size 149 stays normal', () => {
    assert.equal(lines(enc([line('a'.repeat(20), { size: 149 })])).length, 1);
});
check('double size is centred in half the width', () => {
    assert.deepEqual(lines(enc([line('ab', { size: 200, align: 'c' })])), [' '.repeat(7) + 'ab']);
});
check('word wrap at 32; a word longer than the width breaks hard', () => {
    assert.deepEqual(lines(enc([line('aaaa bbbb cccc dddd eeee ffff gggg hhhh')])), ['aaaa bbbb cccc dddd eeee ffff', 'gggg hhhh']);
    assert.deepEqual(lines(enc([line('x'.repeat(70))])).map((l) => l.length), [32, 32, 6]);
});
check('80 mm is 48 characters wide', () => {
    assert.deepEqual(lines(enc([line('x'.repeat(100))], { paper: 80 })).map((l) => l.length), [48, 48, 4]);
});
check('align by spaces: right, centre (floor)', () => {
    assert.deepEqual(lines(enc([line('ab', { align: 'r' }), line('ab', { align: 'c' }), line('abc', { align: 'c' })])), [' '.repeat(30) + 'ab', ' '.repeat(15) + 'ab', ' '.repeat(14) + 'abc']);
});
check('line feeds in a cell break lines', () => {
    assert.deepEqual(lines(enc([line('one\ntwo')])), ['one', 'two']);
});
check('rules: solid and thin are 32 dashes, dashed is "- " repeated, none twice in a row', () => {
    const l = lines(enc([line('a', { above: 'solid', below: 'dashed' }), line('b', { above: 'dashed' })]));
    assert.deepEqual(l, ['-'.repeat(32), 'a', '- '.repeat(15) + '-', 'b']);
});
check('table: columns after the first take their longest content, the first takes the rest', () => {
    const l = lines(enc([
        row(0, cell('Item', { bold: true }), cell('Price', { bold: true }), cell('Qty', { bold: true }), cell('Amount', { bold: true, align: 'r' })),
        row(0, cell('Biogesic 500mg', { span: 4 })),
        row(0, cell(''), cell('P6.50'), cell('1'), cell('P6.50', { align: 'r' })),
        row(0, cell('CHANGE'), cell('', { span: 2 }), cell('P13.50', { align: 'r' }))
    ]));
    // widths: price 5, qty 3, amount 6; first = 32 - 14 - 3 = 15
    assert.deepEqual(l, [
        'Item            Price Qty Amount',
        'Biogesic 500mg',
        '                P6.50 1    P6.50',
        'CHANGE' + ' '.repeat(20) + 'P13.50'
    ]);
});
check('table: a first cell wraps in its own column', () => {
    const l = lines(enc([row(0, cell('a'.repeat(20)), cell('9')), row(0, cell('x'), cell('12345678901234567'))]));
    // second column 17: first = 32 - 17 - 1 = 14
    assert.deepEqual(l, ['a'.repeat(14) + ' 9', 'a'.repeat(6), 'x' + ' '.repeat(14) + '12345678901234567']);
});
check('table: a first column under 10 characters stacks its cell above the others', () => {
    const l = lines(enc([row(0, cell('Long name here'), cell('12345678901234', { align: 'r' }), cell('1234567890', { align: 'r' }))]));
    // 14 + 10 + 2 separators = 26 -> first 6 (< 10): the name on its own line, the rest on the next, flush right
    // (the two columns and the one space between them are 25 wide: 7 spaces lead)
    assert.deepEqual(l, ['Long name here', ' '.repeat(7) + '12345678901234 1234567890']);
});
check('table: a stacked row whose first cell is empty prints only the second line', () => {
    const l = lines(enc([row(0, cell('Long name here'), cell('12345678901234'), cell('1234567890')), row(0, cell(''), cell('1'), cell('2'))]));
    assert.deepEqual(l, ['Long name here', ' '.repeat(7) + '12345678901234 1234567890', ' '.repeat(7) + '1' + ' '.repeat(14) + '2']);
});
check('table: a stacked row is one line when its first cell is one line that ends a space before the others start', () => {
    // widths: price 7, qty 3, amount 10 -> first 9 (< 10): stacked; the others start at column 10 of 32
    const c = (t, o = {}) => cell(t, o);
    const l = lines(enc([
        row(0, c('Item'), c('Price'), c('Qty'), c('Amount', { align: 'r' })),
        row(0, c(''), c('P999.00'), c('1'), c('P999.00', { align: 'r' })),
        row(0, c('Cash Payment'), c('', { span: 2 }), c('-P1,000.00', { align: 'r' })),
        row(0, c('CHANGE'), c('', { span: 2 }), c('P465.47', { align: 'r' })),
        row(0, c('TOTAL:', { bold: true }), c('4 Items', { span: 2 }), c('P1,034.53', { align: 'r' })),
        row(0, c('A very long item name that wraps'), c('', { span: 2 }), c('P5.00', { align: 'r' }))
    ]));
    assert.deepEqual(l, [
        'Item      Price   Qty     Amount',
        '          P999.00 1      P999.00',
        'Cash Payment          -P1,000.00',
        'CHANGE                   P465.47',
        'TOTAL:    4 Items      P1,034.53',
        'A very long item name that wraps',
        '                           P5.00'
    ]);
});
check('table: a first cell with no space before the others (or that wraps) keeps its own line', () => {
    const l = lines(enc([
        row(0, cell('Discount 10%'), cell('12345678901234567890')),
        row(0, cell('x'), cell('1234567890123456789012'))
    ]));
    // 20 and 22 wide: first = 9 (stacked), the others start at column 10: "Discount 10%" (12) does not fit before it, "x" does
    assert.deepEqual(l, ['Discount 10%', ' '.repeat(10) + '12345678901234567890', 'x' + ' '.repeat(9) + '1234567890123456789012']);
});
check('table: a cell over several columns spans them; a table is the rows of one index', () => {
    const l = lines(enc([row(0, cell('a'), cell('b')), row(1, cell('c'), cell('d')), row(1, cell('e', { span: 2 }))]));
    // the second column is 1 wide and the first takes the other 30 (a table fills the paper's width)
    assert.deepEqual(l, ['a' + ' '.repeat(30) + 'b', 'c' + ' '.repeat(30) + 'd', 'e']);
});
check('table: a rule below a row and above the next prints once', () => {
    const l = lines(enc([row(0, cell('a', { below: 'solid' })), row(0, cell('b', { above: 'solid' }))]));
    assert.deepEqual(l, ['a', '-'.repeat(32), 'b']);
});
check('barcode: GS v 0 raster header, height capped at 80, text centred under it', () => {
    const b = enc([['B', 'POS 1', 110, 50, [0, 1, 3, 2]]]);
    const h = hex(b);
    assert.ok(h.startsWith(START + '1d7630' + '00' + '3000' + '5000'));
    // 50 modules * 2 = 100 dots, left = 142: module 0 (dots 142, 143) black = byte 17, bits 0x03
    const data = b.slice(5 + 8, 5 + 8 + 48);
    assert.equal(data[17], 0x03);
    const after = Buffer.from(b.slice(5 + 8 + 48 * 80)).toString('latin1');
    assert.ok(after.startsWith(' '.repeat(13) + 'POS 1\n'));
});
check('barcode: 1 dot per module when 2 would not fit; 80 mm has a 72-byte row', () => {
    const wide = hex(enc([['B', '', 20, 200, [0, 1]]]));
    assert.ok(wide.startsWith(START + '1d763000' + '3000' + '1400'));
    assert.ok(hex(enc([['B', '', 20, 50, [0, 1]]], { paper: 80 })).startsWith(START + '1d763000' + '4800' + '1400'));
});
check('logo prints nothing without a bitmap, and a centred raster with one', () => {
    assert.equal(hex(enc([['G', 'logo.png']])), START + END);
    const logo = { width: 8, height: 2, data: new Uint8Array([0xff, 0x80]) };
    const b = enc([['G', 'logo.png']], { logo });
    assert.ok(hex(b).startsWith(START + '1d763000' + '3000' + '0200'));
    // 8 dots wide, left = 188 (byte 23, bit 4): the row of 8 black dots is 0x0f then 0xf0; the second row's one dot 0x08
    assert.equal(b[5 + 8 + 23], 0x0f);
    assert.equal(b[5 + 8 + 24], 0xf0);
    assert.equal(b[5 + 8 + 48 + 23], 0x08);
});
check('a line with no words but a rule prints only the rule (a reading\'s dividing line)', () => {
    assert.deepEqual(lines(enc([line('a'), ['L', [[], 1, 'l', 100, 'dashed', '', '']], line('b')])), ['a', '- '.repeat(15) + '-', 'b']);
});
check('void mark: = rules, centred lines, the title at double size', () => {
    const b = enc([['V', [cell('VOID', { size: 200, bold: true }), cell('No. 7')]]]);
    assert.deepEqual(lines(b), ['='.repeat(32), ' '.repeat(6) + 'VOID', ' '.repeat(13) + 'No. 7', '='.repeat(32)]);
    assert.ok(hex(b).includes('1d2111' + '20'.repeat(6) + '1b4501' + Buffer.from('VOID').toString('hex')));
});

check('paper length from the bytes: 30 dots a line, double size twice, raster rows, ESC d lines; 8 dots to the mm, 60 mm/s', () => {
    // two normal lines (60) + the 4-line feed (120) = 180 dots = 22.5 mm = 375 ms
    assert.equal(escpos.paperDots(enc([line('a'), line('b')])), 180);
    assert.equal(escpos.paperMm(enc([line('a'), line('b')])), 22.5);
    assert.equal(escpos.feedMs(enc([line('a'), line('b')])), 375);
    assert.equal(escpos.speed, 60);
    // a double size line is 60 dots and does not make the next one tall; a wrapped one is two of them
    assert.equal(escpos.paperDots(enc([line('a'.repeat(20), { size: 200 }), line('b')])), 60 * 2 + 30 + 120);
    // a barcode: its rows (80 capped) then its text line; the logo: its rows
    assert.equal(escpos.paperDots(enc([['B', 'POS 1', 110, 50, [0, 1]]])), 80 + 30 + 120);
    assert.equal(escpos.paperDots(enc([['G', 'x']], { logo: { width: 8, height: 40, data: new Uint8Array(40) } })), 40 + 120);
    // a raster whose data holds bytes that look like commands is skipped whole
    assert.equal(escpos.paperDots(enc([['B', '', 20, 50, [0, 49]]])), 20 + 120);
});

// the pinned vectors: today's encoder must give the bytes the file holds
const file = path.join(dir, 'escpos_vectors.json');
if (fs.existsSync(file)) {
    const v = JSON.parse(fs.readFileSync(file, 'utf8'));
    check('vectors: ' + v.vectors.length + ' receipts, 58 and 80 mm, match the encoder', () => {
        assert.ok(v.vectors.length > 0);
        for (const x of v.vectors) {
            for (const paper of [58, 80]) {
                assert.equal(hex(escpos.encode(x.blocks, { paper, cut: true })), x.bytes[paper], `${x.case} ${x.language} #${x.index} ${paper} mm`);
            }
        }
    });
}
const documents = path.join(dir, 'escpos_document_vectors.json');
if (fs.existsSync(documents)) {
    const v = JSON.parse(fs.readFileSync(documents, 'utf8'));
    check('document vectors: ' + v.vectors.length + ' readings and slips match the encoder', () => {
        assert.ok(v.vectors.length > 0);
        for (const x of v.vectors) {
            for (const paper of [58, 80]) {
                assert.equal(hex(escpos.encode(x.blocks, { paper, cut: true })), x.bytes[paper], `${x.name} ${x.language} ${paper} mm`);
            }
        }
    });
}
// ---- the direct printer's failure words (#402): window.RposPrinter.reason, from the built public/js/rpos-printer.js
const printerWith = (nav, extra = {}) => {
    const store = extra.store || {};
    const window = extra.window || {};
    const localStorage = { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } };
    const document = extra.document || { dispatchEvent() {}, querySelector: () => null, getElementById: () => null };
    vm.runInNewContext(fs.readFileSync(path.join(dir, '../../public/js/rpos-printer.js'), 'utf8'), { window, navigator: nav, localStorage, document, CustomEvent: class {}, console, setTimeout });
    return window.RposPrinter;
};
const err = (name, message) => Object.assign(new Error(message), { name });
const win = { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130', userAgentData: { platform: 'Windows' } };
const linux = { userAgent: 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130', userAgentData: { platform: 'Linux' } };
const winUaOnly = { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130' };
/** connect('usb') where the picked device fails at `fail` (open or claim) with `name`; the error it gave, and the printer */
const usbConnect = async (nav, fail, name) => {
    const device = { opened: false, configuration: null, vendorId: 1, productId: 2, productName: 'P' };
    device.open = async () => { if (fail === 'open') { throw err(name, 'Access denied.'); } device.opened = true; };
    device.selectConfiguration = async () => { device.configuration = { interfaces: [{ interfaceNumber: 0, alternates: [{ interfaceClass: 7, alternateSetting: 0, endpoints: [{ direction: 'out', type: 'bulk', endpointNumber: 1 }] }] }] }; };
    device.claimInterface = async () => { if (fail === 'claim') { throw err(name, 'Unable to claim interface.'); } };
    const printer = printerWith({ ...nav, usb: { getDevices: async () => [], requestDevice: async () => device } });
    try { await printer.connect('usb'); } catch (e) { return { printer, e }; }
    return { printer, e: null };
};
const asyncChecks = [];
const checkAsync = (name, fn) => asyncChecks.push([name, fn]);
const rejection = async (printer, kind) => { try { await printer.connect(kind); } catch (e) { return e; } return null; };

for (const [os, nav, expected] of [['Windows', win, 'usb_held'], ['Windows (user agent only)', winUaOnly, 'usb_held'], ['Linux', linux, 'usb_busy']]) {
    for (const fail of ['open', 'claim']) {
        for (const name of ['SecurityError', 'NetworkError', 'InvalidStateError']) {
            checkAsync(`USB ${fail} ${name} on ${os} gives ${expected}`, async () => {
                const { printer, e } = await usbConnect(nav, fail, name);
                assert.equal(e.name, 'UsbHeld');
                assert.equal(printer.reason(e), expected);
                assert.equal(printer.refused(e), false);
            });
        }
    }
}
checkAsync('a cancelled USB chooser still reads as cancelled', async () => {
    const printer = printerWith({ ...win, usb: { getDevices: async () => [], requestDevice: async () => { throw err('NotFoundError', 'No device selected.'); } } });
    const e = await rejection(printer, 'usb');
    assert.equal(e.name, 'NotFoundError');
    assert.equal(printer.refused(e), true);
    assert.equal(printer.reason(e), 'cancelled');
});
checkAsync('Web Bluetooth with no adapter gives no_bluetooth, not cancelled', async () => {
    const printer = printerWith({ ...win, bluetooth: { requestDevice: async () => { throw err('NotFoundError', 'Bluetooth adapter not available.'); } } });
    assert.equal(printer.reason(await rejection(printer, 'ble')), 'no_bluetooth');
    assert.equal(printer.reason(err('NotFoundError', 'Bluetooth adapter not available.')), 'no_bluetooth');
    assert.equal(printer.refused(err('NotFoundError', 'Bluetooth adapter not available.')), false);
});
checkAsync('Web Bluetooth getAvailability() false gives no_bluetooth without opening the chooser', async () => {
    let asked = false;
    const printer = printerWith({ ...win, bluetooth: { getAvailability: async () => false, requestDevice: async () => { asked = true; } } });
    assert.equal(printer.reason(await rejection(printer, 'ble')), 'no_bluetooth');
    assert.equal(asked, false);
});
checkAsync('a cancelled Bluetooth chooser reads as cancelled', async () => {
    const printer = printerWith({ ...win, bluetooth: { getAvailability: async () => true, requestDevice: async () => { throw err('NotFoundError', 'User cancelled the requestDevice() chooser.'); } } });
    assert.equal(printer.reason(await rejection(printer, 'ble')), 'cancelled');
});
checkAsync('a plain permission refusal stays denied; the rest is error', async () => {
    const printer = printerWith(win);
    assert.equal(printer.reason(err('NotAllowedError', 'Permission denied.')), 'denied');
    assert.equal(printer.reason(err('NotAllowedError', 'Failed')), 'denied');
    assert.equal(printer.reason(err('SecurityError', 'Access to the Serial API is disallowed')), 'denied');
    assert.equal(printer.reason(err('AbortError', 'The user aborted a request.')), 'cancelled');
    assert.equal(printer.reason(new Error('boom')), 'error');
});
// ---- the settings section's status line (#402): one message at a time, serial_open, Chrome on Linux without Web Bluetooth
const settingsBox = (nav, { saved = null, api = { usb: true, ble: false, serial: true }, connect = async () => {} } = {}) => {
    const clicks = {};
    const el = (id) => ({ textContent: '', style: {}, disabled: false, value: '', checked: false, dataset: {}, classList: { add() {}, remove() {} }, addEventListener(ev, fn) { if (ev === 'click') { clicks[id] = fn; } } });
    const els = {};
    ['rpos_direct_status', 'rpos_direct_usb', 'rpos_direct_ble', 'rpos_direct_serial', 'rpos_direct_test', 'rpos_direct_forget', 'rpos_direct_paper', 'rpos_direct_cut'].forEach((id) => { els[id] = el(id); });
    const box = { dataset: { noapi: 'No {api}. Use Chrome or Edge.', nolinuxble: 'Chrome on Linux keeps Bluetooth printing off.', ready: 'Connected: {name}.', away: 'Away.', none: 'No printer chosen.', error: 'Could not print: {error}.', serialopen: 'That port did not open.', kindusb: 'USB' } };
    const document = { getElementById: (id) => els[id] || null, body: { addEventListener() {} }, addEventListener() {}, readyState: 'complete', querySelectorAll: () => [box] };
    const printer = printerWith(nav, {});
    const P = { support: () => api, saved: () => saved, state: () => ({ state: 'idle', error: '' }), present: async () => true, paper: () => 58, cut: () => true, reason: printer.reason, connect, test: async () => {}, forget: async () => {}, setPaper() {}, setCut() {} };
    const window = { RposPrinter: P, rposPage: (fn) => fn(document) };
    vm.runInNewContext(fs.readFileSync(path.join(dir, '../../public/js/rpos-printer-settings.js'), 'utf8'), { window, document, navigator: nav, console });
    return { els, clicks };
};
const settle = () => new Promise((r) => setTimeout(r, 0));
checkAsync('status line: no printer chosen shows the API note; a connected USB printer does not', async () => {
    const a = settingsBox(win);
    await settle();
    assert.equal(a.els.rpos_direct_status.textContent, 'No printer chosen. No Web Bluetooth. Use Chrome or Edge.');
    const b = settingsBox(win, { saved: { kind: 'usb', name: 'POS58 Printer' } });
    await settle();
    assert.equal(b.els.rpos_direct_status.textContent, 'Connected: POS58 Printer.');
    assert.equal(b.els.rpos_direct_ble.disabled, true);
});
checkAsync('status line: Chrome on Linux without Web Bluetooth gets the Linux note, other browsers the Chrome-or-Edge one', async () => {
    const chromeLinux = { userAgent: 'x', userAgentData: { platform: 'Linux', brands: [{ brand: 'Chromium' }, { brand: 'Google Chrome' }] } };
    const a = settingsBox(chromeLinux);
    await settle();
    assert.equal(a.els.rpos_direct_status.textContent, 'No printer chosen. Chrome on Linux keeps Bluetooth printing off.');
    const firefox = settingsBox({ userAgent: 'Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0' });
    await settle();
    assert.match(firefox.els.rpos_direct_status.textContent, /Use Chrome or Edge/);
    const chromeWin = settingsBox(win);
    await settle();
    assert.match(chromeWin.els.rpos_direct_status.textContent, /Use Chrome or Edge/);
});
checkAsync('serial port that will not open: reason serial_open, and the status is that sentence alone', async () => {
    const printer = printerWith({ ...linux, serial: { getPorts: async () => [], requestPort: async () => ({ open: async () => { throw err('NetworkError', "Failed to execute 'open' on 'SerialPort': Failed to open serial port."); }, getInfo: () => ({}) }) } });
    const e = await rejection(printer, 'serial');
    assert.equal(e.name, 'SerialOpen');
    assert.equal(printer.reason(e), 'serial_open');
    assert.equal(printer.refused(e), false);
    const chromeLinux = { userAgent: 'x', userAgentData: { platform: 'Linux', brands: [{ brand: 'Chromium' }] } };
    const { els, clicks } = settingsBox(chromeLinux, { connect: async () => { throw e; } });
    await settle();
    clicks.rpos_direct_serial();
    await settle(); await settle();
    assert.equal(els.rpos_direct_status.textContent, 'That port did not open.');
});
checkAsync('the receipt-time toast shows the page\'s own line (tl) for a Windows-held USB printer, English only without the attribute', async () => {
    const tl = 'Hawak ng Windows ang USB printer na ito, kaya hindi ito maabot ng browser.';
    const good = JSON.stringify({ usb_held: tl });
    for (const attrs of [{ 'data-rpos-direct-failed': 'Hindi nakapag-print.', 'data-rpos-direct-reasons': good }, { 'data-rpos-direct-failed': 'Could not print.' }, { 'data-rpos-direct-failed': 'Hindi nakapag-print.', 'data-rpos-direct-reasons': '{not json' }]) {
        const toasts = [];
        const page = { getAttribute: (k) => (k in attrs ? attrs[k] : null) };
        const feed = { classList: { contains: () => false }, querySelector: () => null };
        const document = { dispatchEvent() {}, getElementById: () => null, querySelector: (q) => (q.includes('data-rpos-direct-failed') ? page : feed) };
        const device = { opened: true, configuration: { interfaces: [{ interfaceNumber: 0, alternates: [{ interfaceClass: 7, alternateSetting: 0, endpoints: [{ direction: 'out', type: 'bulk', endpointNumber: 1 }] }] }] }, vendorId: 1, productId: 2, claimInterface: async () => { throw err('SecurityError', 'Access denied.'); } };
        const window = { RposEscpos: { readFeed: () => [1], encode: () => new Uint8Array(1) }, rposToast: (t) => toasts.push(t) };
        const store = { rpos_direct_printer: JSON.stringify({ kind: 'usb', name: 'P', vid: 1, pid: 2 }) };
        const printer = printerWith({ ...win, usb: { getDevices: async () => [device] } }, { window, document, store });
        assert.equal(await printer.printFeed(feed, false), false);
        assert.equal(toasts.length, 1);
        if (attrs['data-rpos-direct-reasons'] === good) { assert.equal(toasts[0], 'Hindi nakapag-print. ' + tl); }
        else if (!attrs['data-rpos-direct-reasons']) { assert.match(toasts[0], /^Could not print\. \(Windows is using this USB printer/); }
        else { assert.match(toasts[0], /^Hindi nakapag-print\. \(Windows is using/); }
    }
});
for (const [name, fn] of asyncChecks) {
    try { await fn(); passed++; } catch (e) { console.error('FAIL ' + name + '\n' + e.message); process.exitCode = 1; }
}

console.log(`escpos: ${passed} checks passed${process.exitCode ? ', some FAILED' : ''}`);
