/*
 * Settings > Receipt > Direct printer (this device) (#383; modules/config/views/receipt.php, the box [data-rpos-direct]):
 * Connect by USB / Bluetooth / serial, the paper width and cut, Test print and Forget, and a status line for every
 * state: the browser lacks the API, no printer chosen, connected, not connected right now, printing, a refusal (the
 * browser did not allow it, or no printer was picked), an error. The words ride on the box as data-*. The printer
 * itself is ts/rpos-printer.ts (window.RposPrinter); the choice stays in this device's localStorage. ES2015.
 */
(function () {
    'use strict';

    if (window.rposPrinterSettings) { return; }
    window.rposPrinterSettings = true;

    type Kind = 'usb' | 'ble' | 'serial';
    var KINDS: Kind[] = ['usb', 'ble', 'serial'];
    var APIS: Record<Kind, string> = { usb: 'WebUSB', ble: 'Web Bluetooth', serial: 'Web Serial' };

    var setup = function (box: HTMLElement) {
        if (box.dataset.rposReady === '1') { return; }
        box.dataset.rposReady = '1';
        var P = window.RposPrinter;
        var words = box.dataset as Record<string, string | undefined>;
        var $ = function <T extends HTMLElement>(id: string) { return document.getElementById(id) as T | null; };
        var status = $('rpos_direct_status')!;
        var buttons = KINDS.map(function (k) { return $<HTMLButtonElement>('rpos_direct_' + k)!; });
        var test = $<HTMLButtonElement>('rpos_direct_test')!, forget = $<HTMLButtonElement>('rpos_direct_forget')!;
        var paper = $<HTMLSelectElement>('rpos_direct_paper')!, cut = $<HTMLInputElement>('rpos_direct_cut')!;
        var sentence: string | null = null; // the last refusal or error, until something else happens
        var present = false;

        var fill = function (text: string | undefined, values: Record<string, string>) {
            return (text || '').replace(/\{(\w+)\}/g, function (_m, key: string) { return values[key] || ''; });
        };
        var toast = function (text: string, type: string) { if (window.rposToast) { window.rposToast(text, type); } };

        if (!P) {
            status.textContent = words.noapiany || '';
            buttons.concat([test, forget]).forEach(function (el) { el.disabled = true; });
            paper.disabled = true;
            cut.disabled = true;
            return;
        }
        var api = P.support();
        var missing = KINDS.filter(function (k) { return !api[k]; });
        var none = missing.length === 3;

        // Chrome on Linux keeps Web Bluetooth behind a flag, so "Use Chrome or Edge" would be wrong there
        var chromeOnLinux = function (): boolean {
            var data = (navigator as Navigator & { userAgentData?: { platform?: string; brands?: { brand: string }[] } }).userAgentData;
            return !!data && data.platform === 'Linux' && (data.brands || []).some(function (b) { return b.brand === 'Chromium'; });
        };

        var draw = function () {
            var saved = P!.saved();
            var busy = P!.state().state === 'printing';
            var text: string;
            if (none) {
                text = words.noapiany || '';
            } else if (busy) {
                text = words.printing || '';
            } else if (sentence !== null) {
                text = sentence;
            } else if (!saved) {
                text = words.none || '';
            } else {
                text = fill(present ? words.ready : words.away, { name: saved.name, kind: words['kind' + saved.kind] || saved.kind });
            }
            // one message in the status line: the state (connected, printing, a refusal or error), or, only when no printer is
            // chosen and nothing failed, the note on a missing API; with a printer, the greyed-out button is enough
            if (!none && missing.length > 0 && sentence === null && !busy && !saved) {
                text += ' ' + missing.map(function (k) {
                    return k === 'ble' && chromeOnLinux() && words.nolinuxble ? words.nolinuxble : fill(words.noapi, { api: APIS[k] });
                }).join(' ');
            }
            status.textContent = text;
            // a refusal or an error reads in red (the theme's danger ink)
            status.style.color = sentence !== null && !busy && !none ? 'var(--r-danger-ink, #b91c1c)' : '';
            buttons.forEach(function (b, i) { b.disabled = busy || missing.indexOf(KINDS[i]) >= 0; });
            test.disabled = busy || !saved || none;
            forget.disabled = busy || !saved;
            paper.disabled = none;
            cut.disabled = none;
        };
        var look = function () { P!.present().then(function (here) { present = here; draw(); }); };

        // a refusal says so; an error says why (the browser's own words), and receipts keep the print window meanwhile
        var failed = function (e: unknown) {
            var name = e && (e as Error).name ? (e as Error).name : '';
            var why = e && (e as Error).message ? (e as Error).message : String(e);
            var kind = P!.reason(e);
            if (kind === 'error') {
                sentence = fill(words.error, { error: (name ? name + ': ' + why : why).replace(/[.\s]+$/, '') });
            } else {
                // usb_held, usb_busy, no_bluetooth, cancelled, denied: the words ride on the box as data-usbheld, ...
                sentence = words[kind.replace('_', '')] || '';
            }
        };

        buttons.forEach(function (b, i) {
            b.addEventListener('click', function () {
                sentence = null;
                P!.connect(KINDS[i]).then(function () { sentence = null; look(); }, function (e) { failed(e); look(); });
            });
        });
        test.addEventListener('click', function () {
            sentence = null;
            P!.test(words.shop || '', new Date().toLocaleString()).then(function () {
                toast(words.sent || '', 'success');
                look();
            }, function (e) { failed(e); look(); });
        });
        forget.addEventListener('click', function () {
            sentence = null;
            P!.forget().then(function () { toast(words.forgotten || '', 'success'); look(); });
        });
        paper.value = String(P.paper());
        cut.checked = P.cut();
        paper.addEventListener('change', function () { P!.setPaper(paper.value === '80' ? 80 : 58); });
        cut.addEventListener('change', function () { P!.setCut(cut.checked); });
        document.addEventListener('rpos-printer', draw);
        draw();
        look();
    };

    var start = function (root: Document | HTMLElement) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-rpos-direct]'), setup);
    };
    document.body.addEventListener('htmx:load', function (e) { start((e as CustomEvent).detail.elt); });
    (window.rposPage || function (fn: RposPageStart) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(start);
})();
