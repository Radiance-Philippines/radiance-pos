/*
 * Direct printing to a thermal receipt printer (#383), with no driver and no print dialog: the receipt on the page is
 * read into blocks and encoded as ESC/POS (ts/rpos-escpos.ts), and the bytes go over
 * - WebUSB (the printer-class interface's bulk OUT endpoint),
 * - Web Bluetooth LE (the first writable characteristic of the usual printer services),
 * - Web Serial (Bluetooth Classic SPP, and USB-serial printers).
 * The choice is this device's own (localStorage "rpos_direct_printer"; never saved in the shop). Where the browser lets
 * it, the printer is found again without asking (usb.getDevices, serial.getPorts, bluetooth.getDevices); where it
 * needs a tap, the Print button's tap is the gesture. When nothing is set, or sending fails, the page's
 * window.print() runs exactly as before. window.RposPrinter is this file's door; the connection lives here, so it
 * survives the page swaps (rposPage). The chunking and the delays are in docs/PRINTERS.md.
 */
(function () {
    'use strict';

    if (window.RposPrinter) { return; }

    type Kind = 'usb' | 'ble' | 'serial';
    interface Saved { kind: Kind; name: string; vid?: number; pid?: number; serial?: string; id?: string }
    type Any = any; // eslint-disable-line @typescript-eslint/no-explicit-any -- the browser's USB, Bluetooth and Serial types are not in lib.dom

    var KEY = 'rpos_direct_printer', PAPER = 'rpos_direct_paper', CUT = 'rpos_direct_cut';
    var SPP = '00001101-0000-1000-8000-00805f9b34fb';
    var BLE_SERVICES = [
        '000018f0-0000-1000-8000-00805f9b34fb',
        'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
        '49535343-fe7d-4ae5-8fa9-9fafd205e455',
        '0000ff00-0000-1000-8000-00805f9b34fb'
    ];
    var USB_CHUNK = 4096, SERIAL_CHUNK = 1024, BLE_CHUNK = 100, BLE_MIN = 20, BLE_PAUSE = 20, SERIAL_BAUD = 9600;

    var nav = navigator as Any;
    var support = function () { return { usb: !!nav.usb, ble: !!nav.bluetooth, serial: !!nav.serial }; };
    var sleep = function (ms: number) { return new Promise<void>(function (done) { setTimeout(done, ms); }); };

    // ----------------------------------------------------------------- what this device remembers
    var read = function (): Saved | null {
        try {
            var v = JSON.parse(localStorage.getItem(KEY) || 'null');
            return v && (v.kind === 'usb' || v.kind === 'ble' || v.kind === 'serial') ? v as Saved : null;
        } catch (e) { return null; }
    };
    var write = function (v: Saved | null) {
        try { if (v) { localStorage.setItem(KEY, JSON.stringify(v)); } else { localStorage.removeItem(KEY); } } catch (e) { /* storage refused */ }
        changed();
    };
    var paper = function (): 58 | 80 { return localStorage.getItem(PAPER) === '80' ? 80 : 58; };
    var cut = function (): boolean { return localStorage.getItem(CUT) !== '0'; };

    // the live state, for the settings section: idle, connecting, printing, error
    var state = 'idle', lastError = '';
    var changed = function () { document.dispatchEvent(new CustomEvent('rpos-printer')); };
    var set = function (s: string, error?: string) { state = s; lastError = error || ''; changed(); };

    // ----------------------------------------------------------------- USB
    var HELD = ['SecurityError', 'NetworkError', 'InvalidStateError', 'NotAllowedError'];
    var held = function (e: Any): Any {
        if (!e || HELD.indexOf(e.name) < 0) { return e; }
        var err = new Error(e.name + ': ' + String(e.message || '')) as Any;
        err.name = 'UsbHeld';
        return err;
    };
    var usbClaim = async function (device: Any) {
        // a failure here, after the person picked the device, is the system holding it (Windows' usbprint.sys, a Linux
        // usblp or CUPS job), not a refusal by the browser: UsbHeld, so the page can say so (#402)
        try {
            if (!device.opened) { await device.open(); }
            if (device.configuration === null) { await device.selectConfiguration(1); }
        } catch (e) { throw held(e); }
        var found: Any = null;
        device.configuration.interfaces.forEach(function (iface: Any) {
            if (found) { return; }
            iface.alternates.forEach(function (alt: Any) {
                if (found || alt.interfaceClass !== 7) { return; }
                var ep = alt.endpoints.filter(function (e: Any) { return e.direction === 'out' && e.type === 'bulk'; })[0];
                if (ep) { found = { iface: iface, alt: alt, ep: ep }; }
            });
        });
        if (!found) { throw new Error('no printer interface'); }
        try { await device.claimInterface(found.iface.interfaceNumber); } catch (e) { throw held(e); }
        if (found.alt.alternateSetting !== 0) { await device.selectAlternateInterface(found.iface.interfaceNumber, found.alt.alternateSetting); }
        return found;
    };
    var usbFind = async function (saved: Saved | null, prompt: boolean): Promise<Any> {
        var list: Any[] = await nav.usb.getDevices();
        var hit = list.filter(function (d) {
            return saved && d.vendorId === saved.vid && d.productId === saved.pid && (!saved.serial || d.serialNumber === saved.serial);
        })[0];
        if (hit) { return hit; }
        if (!prompt) { throw new Error('needs a tap'); }
        return nav.usb.requestDevice({ filters: [{ classCode: 7 }] });
    };
    var usbSend = async function (saved: Saved | null, bytes: Uint8Array, prompt: boolean, onStart?: () => void): Promise<Saved> {
        var device = await usbFind(saved, prompt);
        var found = await usbClaim(device);
        if (onStart) { onStart(); }
        try {
            for (var at = 0; at < bytes.length; at += USB_CHUNK) {
                await device.transferOut(found.ep.endpointNumber, bytes.slice(at, at + USB_CHUNK));
            }
        } finally {
            try { await device.releaseInterface(found.iface.interfaceNumber); await device.close(); } catch (e) { /* gone already */ }
        }
        return { kind: 'usb', name: device.productName || 'USB', vid: device.vendorId, pid: device.productId, serial: device.serialNumber || undefined };
    };

    // ----------------------------------------------------------------- Bluetooth LE
    var ble: { device: Any; char: Any } | null = null;
    var bleChar = async function (server: Any): Promise<Any> {
        for (var i = 0; i < BLE_SERVICES.length; i++) {
            try {
                var service = await server.getPrimaryService(BLE_SERVICES[i]);
                var chars: Any[] = await service.getCharacteristics();
                var hit = chars.filter(function (c) { return c.properties.write || c.properties.writeWithoutResponse; })[0];
                if (hit) { return hit; }
            } catch (e) { /* not this service */ }
        }
        throw new Error('no writable characteristic');
    };
    var bleConnect = async function (saved: Saved | null, prompt: boolean): Promise<{ device: Any; char: Any }> {
        if (ble && ble.device.gatt.connected && (!saved || !saved.id || ble.device.id === saved.id)) { return ble; }
        var device: Any = null;
        if (saved && saved.id && nav.bluetooth.getDevices) {
            var known: Any[] = await nav.bluetooth.getDevices();
            device = known.filter(function (d) { return d.id === saved.id; })[0] || null;
        }
        if (!device) {
            if (!prompt) { throw new Error('needs a tap'); }
            var radio = true;
            try { if (nav.bluetooth.getAvailability) { radio = (await nav.bluetooth.getAvailability()) !== false; } } catch (e) { radio = true; }
            if (!radio) { var none = new Error('Bluetooth is not available') as Any; none.name = 'NoBluetooth'; throw none; }
            try {
                device = await nav.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: BLE_SERVICES });
            } catch (e) {
                if (noRadio(e)) { var gone = new Error(String((e as Any).message || 'Bluetooth adapter not available')) as Any; gone.name = 'NoBluetooth'; throw gone; }
                throw e;
            }
        }
        var server = await device.gatt.connect();
        var char = await bleChar(server);
        device.addEventListener('gattserverdisconnected', function () { ble = null; changed(); });
        ble = { device: device, char: char };
        return ble;
    };
    var bleSend = async function (saved: Saved | null, bytes: Uint8Array, prompt: boolean, onStart?: () => void): Promise<Saved> {
        var link = await bleConnect(saved, prompt);
        if (onStart) { onStart(); }
        var chunk = BLE_CHUNK;
        var quick = !!link.char.properties.writeWithoutResponse && !!link.char.writeValueWithoutResponse;
        for (var at = 0; at < bytes.length;) {
            var part = bytes.slice(at, at + chunk);
            try {
                if (quick) { await link.char.writeValueWithoutResponse(part); } else if (link.char.writeValueWithResponse) { await link.char.writeValueWithResponse(part); } else { await link.char.writeValue(part); }
            } catch (e) {
                if (chunk > BLE_MIN) { chunk = Math.max(BLE_MIN, Math.floor(chunk / 2)); continue; } // the link's packet is smaller: halve
                throw e;
            }
            at += part.length;
            await sleep(BLE_PAUSE);
        }
        return { kind: 'ble', name: link.device.name || 'Bluetooth', id: link.device.id };
    };

    // ----------------------------------------------------------------- Serial
    var serialFind = async function (saved: Saved | null, prompt: boolean): Promise<Any> {
        var ports: Any[] = await nav.serial.getPorts();
        var hit = ports.filter(function (p) {
            var info = p.getInfo();
            return saved && saved.vid === info.usbVendorId && saved.pid === info.usbProductId;
        })[0];
        if (!hit && saved && saved.vid === undefined && ports.length === 1) { hit = ports[0]; } // a Bluetooth port has no usb ids
        if (hit) { return hit; }
        if (!prompt) { throw new Error('needs a tap'); }
        return nav.serial.requestPort({ allowedBluetoothServiceClassIds: [SPP] });
    };
    var serialSend = async function (saved: Saved | null, bytes: Uint8Array, prompt: boolean, onStart?: () => void): Promise<Saved> {
        var port = await serialFind(saved, prompt);
        // a port that won't open (a ttyS or COM port with nothing on it, one another program holds): SerialOpen (#402)
        try { await port.open({ baudRate: SERIAL_BAUD }); } catch (err: Any) {
            var e = err;
            if (e && (e.name === 'NetworkError' || e.name === 'InvalidStateError')) {
                var shut = new Error(e.name + ': ' + String(e.message || '')) as Any;
                shut.name = 'SerialOpen';
                throw shut;
            }
            throw e;
        }
        if (onStart) { onStart(); }
        try {
            var writer = port.writable.getWriter();
            try {
                for (var at = 0; at < bytes.length; at += SERIAL_CHUNK) { await writer.write(bytes.slice(at, at + SERIAL_CHUNK)); }
            } finally { writer.releaseLock(); }
        } finally {
            try { await port.close(); } catch (e) { /* gone already */ }
        }
        var info = port.getInfo();
        return { kind: 'serial', name: saved && saved.name ? saved.name : (info.usbVendorId !== undefined ? 'USB serial' : 'Bluetooth serial'), vid: info.usbVendorId, pid: info.usbProductId };
    };

    // ----------------------------------------------------------------- the door
    var send = function (kind: Kind, saved: Saved | null, bytes: Uint8Array, prompt: boolean, onStart?: () => void): Promise<Saved> {
        var s = support();
        if (kind === 'usb') { if (!s.usb) { return Promise.reject(new Error('WebUSB')); } return usbSend(saved, bytes, prompt, onStart); }
        if (kind === 'ble') { if (!s.ble) { return Promise.reject(new Error('Web Bluetooth')); } return bleSend(saved, bytes, prompt, onStart); }
        if (!s.serial) { return Promise.reject(new Error('Web Serial')); }
        return serialSend(saved, bytes, prompt, onStart);
    };

    var message = function (e: Any): string { return e && e.name ? e.name + (e.message ? ': ' + e.message : '') : String(e); };
    /** No Bluetooth radio, or it is off: Chrome rejects requestDevice with NotFoundError "Bluetooth adapter not available." */
    var noRadio = function (e: Any): boolean {
        return !!e && (e.name === 'NoBluetooth' || (e.name === 'NotFoundError' && /adapter/i.test(String(e.message || ''))));
    };
    var windows = function (): boolean {
        var ua = nav.userAgentData && nav.userAgentData.platform;
        return ua ? ua === 'Windows' : /Windows/.test(String(navigator.userAgent || ''));
    };
    var refused = function (e: Any): boolean { return !noRadio(e) && !!e && (e.name === 'NotFoundError' || e.name === 'NotAllowedError' || e.name === 'AbortError') && /chosen|cancel|denied|dismiss|permission|select|gesture|user/i.test(String(e.message || '')); };

    /**
     * Which words a failure gets (the settings section's data-* names): usb_held (Windows owns the USB printer),
     * usb_busy (another program does), no_bluetooth, cancelled (nothing was chosen), denied (a permission), error
     */
    var reason = function (e: Any): string {
        var name = e && e.name ? String(e.name) : '', why = e && e.message ? String(e.message) : '';
        if (name === 'SerialOpen') { return 'serial_open'; }
        if (name === 'UsbHeld') { return windows() ? 'usb_held' : 'usb_busy'; }
        if (noRadio(e)) { return 'no_bluetooth'; }
        if (name === 'SecurityError') { return 'denied'; }
        if (refused(e)) { return /permission|denied|allowed/i.test(why) ? 'denied' : 'cancelled'; }
        if (name === 'NotAllowedError') { return 'denied'; }
        return 'error';
    };

    var bytesFor = function (blocks: RposBlock[], logo?: RposBitmap | null): Uint8Array {
        return window.RposEscpos!.encode(blocks, { paper: paper(), cut: cut(), logo: logo || null });
    };

    /** The shop's logo in the receipt as dots (canvas, luminance threshold), null with none or when it can't be read */
    var logoBitmap = async function (feed: Element): Promise<RposBitmap | null> {
        var img = feed.querySelector('img') as HTMLImageElement | null;
        if (!img) { return null; }
        try {
            if (!img.complete) { await img.decode(); }
            var dots = paper() === 80 ? 576 : 384;
            var ratio = Math.min(1, dots / img.naturalWidth, 160 / img.naturalHeight);
            var w = Math.max(1, Math.round(img.naturalWidth * ratio)), h = Math.max(1, Math.round(img.naturalHeight * ratio));
            var canvas = document.createElement('canvas');
            canvas.width = w; canvas.height = h;
            var ctx = canvas.getContext('2d')!;
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, w, h);
            ctx.drawImage(img, 0, 0, w, h);
            var px = ctx.getImageData(0, 0, w, h).data;
            var stride = Math.ceil(w / 8);
            var data = new Uint8Array(stride * h);
            for (var y = 0; y < h; y++) {
                for (var x = 0; x < w; x++) {
                    var o = (y * w + x) * 4;
                    var luminance = 0.299 * px[o] + 0.587 * px[o + 1] + 0.114 * px[o + 2];
                    if (px[o + 3] > 127 && luminance < 128) { data[y * stride + (x >> 3)] |= 0x80 >> (x & 7); }
                }
            }
            return { width: w, height: h, data: data };
        } catch (e) { return null; } // a logo that can't be drawn (cross-origin): the receipt prints without it
    };

    // a page with no toast system (a reading, a slip): the same words in a soft red note at the top, once, for a few seconds;
    // print_hide keeps it off the paper of the window.print() that follows
    var banner = function (text: string) {
        var old = document.getElementById('rpos-direct-note');
        if (old) { old.remove(); }
        var note = document.createElement('div');
        note.id = 'rpos-direct-note';
        note.className = 'print_hide';
        note.setAttribute('role', 'alert');
        note.style.cssText = 'position:fixed;left:50%;top:12px;transform:translateX(-50%);max-width:90vw;padding:10px 16px;border-radius:14px;'
            + 'background:#fee2e2;color:#7f1d1d;border:1px solid #fca5a5;box-shadow:0 4px 14px rgba(0,0,0,.15);font:14px/1.4 sans-serif;z-index:99999';
        note.textContent = text;
        document.body.appendChild(note);
        window.setTimeout(function () { note.remove(); }, 8000);
    };
    // the page's own words for a failed print (data-rpos-direct-failed on #rpos-receipt-page), then the reason
    var failed = function (e: Any) {
        var page = document.querySelector('[data-rpos-direct-failed]');
        var words = (page && page.getAttribute('data-rpos-direct-failed')) || 'Could not print straight to the printer.';
        var why = reason(e);
        // the page's own lines for these reasons (data-rpos-direct-reasons: JSON, in the shop's language); English only if it has none
        var lines: Any = {};
        try { lines = JSON.parse((page && page.getAttribute('data-rpos-direct-reasons')) || '{}') || {}; } catch (x) { lines = {}; }
        var hint = typeof lines[why] === 'string' ? lines[why] as string : '';
        if (!hint) {
            hint = why === 'usb_held' ? 'Windows is using this USB printer; use Bluetooth or the Windows app' : why === 'usb_busy' ? 'another program is using this USB printer'
                : why === 'no_bluetooth' ? 'this device has no Bluetooth, or it is off' : why === 'serial_open' ? 'that port did not open; pick the printer by its own name' : '';
        }
        var text = hint && typeof lines[why] === 'string' ? words + ' ' + hint : words + ' (' + (hint || message(e)) + ')';
        if (window.rposToast) { window.rposToast(text, 'danger'); } else { banner(text); }
    };

    /** Sends bytes to the chosen printer; `prompt`: a tap is behind this call (the browser may ask which printer) */
    var sendBytes = async function (bytes: Uint8Array, prompt: boolean, kind?: Kind, onStart?: () => void): Promise<Saved> {
        var saved = read();
        var use = kind || (saved ? saved.kind : null);
        if (!use) { throw new Error('no printer set'); }
        if (saved && saved.kind !== use) { saved = null; }
        set('printing');
        try {
            var done = await send(use, saved, bytes, prompt, onStart);
            write(done);
            set('idle');
            return done;
        } catch (e) {
            set('error', message(e));
            throw e;
        }
    };

    // ----------------------------------------------------------------- the on-screen printer's feed, with the paper (#388)
    // Only for a print that goes to the direct printer: the receipt waits at the printer's slit (LED blinking) while it
    // connects, comes out the moment the bytes start going, and takes as long as the paper does (a step per 3 mm);
    // if the sending is slower than the paper the feed holds one step short of the end until it is done. Classes on
    // .radiance-printer (public/css/rpos-sales.css) do the motion; reduced motion: none of it. Any failure or fallback
    // takes the classes off: the page's own animation, as it always was.
    var STEP_MM = 3, STEPS_MIN = 8, STEPS_MAX = 400;
    var calm = function () { return !!window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; };
    var syncStart = function () {
        var el = document.querySelector('.radiance-printer') as HTMLElement | null;
        if (!el || calm()) { return null; }
        el.classList.remove('rpos-sync-run', 'rpos-sync-done');
        el.classList.add('rpos-sync-wait');
        var sending = true, anim: Animation | null = null, held = false, resume: (() => void) | null = null, hold = 0;
        var finished = new Promise<void>(function (done) { resume = done; });
        return {
            /** the bytes start going out: the feed runs for `ms` */
            run: function (ms: number, mm: number) {
                var steps = Math.max(STEPS_MIN, Math.min(STEPS_MAX, Math.round(mm / STEP_MM)));
                el!.style.setProperty('--rpos-sync-ms', Math.max(200, ms) + 'ms');
                el!.style.setProperty('--rpos-sync-steps', String(steps));
                el!.classList.remove('rpos-sync-wait', 'rpos-sync-run');
                void el!.offsetWidth; // a new run starts from the top
                el!.classList.add('rpos-sync-run');
                var wrapper = el!.querySelector('#receipt_wrapper') as HTMLElement | null;
                anim = wrapper && wrapper.getAnimations ? (wrapper.getAnimations()[0] || null) : null;
                var total = Math.max(200, ms);
                if (anim) {
                    // slower to send than the paper: hold at the last step but one until it is sent
                    hold = window.setTimeout(function () { if (sending && anim) { anim.pause(); held = true; } }, total * (steps - 1) / steps);
                    anim.finished.then(function () { finish(); }, function () { finish(); });
                } else { window.setTimeout(finish, total); }
            },
            /** the sending is over (sent or not) */
            sent: function () { sending = false; window.clearTimeout(hold); if (held && anim) { held = false; anim.play(); } },
            /** the paper and the feed are both out */
            done: finished,
            /** it failed or the page prints itself: today's animation */
            cancel: function () { sending = false; window.clearTimeout(hold); el!.classList.remove('rpos-sync-wait', 'rpos-sync-run', 'rpos-sync-done'); if (resume) { resume(); } }
        };
        function finish() { el!.classList.add('rpos-sync-done'); if (resume) { resume(); } }
    };

    window.RposPrinter = {
        support: support,
        saved: read,
        isSet: function () { return read() !== null; },
        paper: paper,
        cut: cut,
        setPaper: function (p: 58 | 80) { localStorage.setItem(PAPER, String(p)); changed(); },
        setCut: function (on: boolean) { localStorage.setItem(CUT, on ? '1' : '0'); changed(); },
        state: function () { return { state: state, error: lastError }; },
        /** Whether the chosen printer can be reached right now, without asking: USB and serial: the browser lists it; Bluetooth: the link is up */
        present: async function () {
            var saved = read();
            if (!saved) { return false; }
            try {
                if (saved.kind === 'usb' && nav.usb) {
                    return (await nav.usb.getDevices()).some(function (d: Any) { return d.vendorId === saved!.vid && d.productId === saved!.pid; });
                }
                if (saved.kind === 'serial' && nav.serial) {
                    return (await nav.serial.getPorts()).some(function (p: Any) {
                        var info = p.getInfo();
                        return saved!.vid === undefined || (info.usbVendorId === saved!.vid && info.usbProductId === saved!.pid);
                    });
                }
                if (saved.kind === 'ble') { return !!ble && !!ble.device.gatt.connected; }
            } catch (e) { return false; }
            return false;
        },
        refused: refused,
        reason: reason,
        /** Choose a printer (a tap): the browser's own list; the link is opened and closed again, nothing is printed */
        connect: async function (kind: Kind) {
            return sendBytes(new Uint8Array(0), true, kind);
        },
        /** The Settings test slip to the chosen printer */
        test: async function (shop: string, time: string) {
            return sendBytes(bytesFor(window.RposEscpos!.testBlocks(shop, time, paper())), true);
        },
        forget: async function () {
            var saved = read();
            try {
                if (saved && saved.kind === 'usb' && nav.usb) {
                    (await nav.usb.getDevices()).forEach(function (d: Any) { if (d.vendorId === saved!.vid && d.productId === saved!.pid && d.forget) { d.forget(); } });
                }
                if (saved && saved.kind === 'serial' && nav.serial) {
                    (await nav.serial.getPorts()).forEach(function (p: Any) { if (p.forget) { p.forget(); } });
                }
                if (ble) { try { ble.device.gatt.disconnect(); } catch (e) { /* gone */ } ble = null; }
                if (saved && saved.kind === 'ble' && nav.bluetooth && nav.bluetooth.getDevices) {
                    (await nav.bluetooth.getDevices()).forEach(function (d: Any) { if (d.id === saved!.id && d.forget) { d.forget(); } });
                }
            } catch (e) { /* the browser keeps its permission; this device forgets the choice all the same */ }
            write(null);
            set('idle');
        },
        /**
         * Print the page's receipt (.radiance-printer-feed) straight to the printer. Resolves true when it was sent;
         * false when nothing is set or the page has no receipt (the caller then uses window.print()); a failure toasts
         * the reason and resolves false too, so the page's own print follows.
         */
        printFeed: async function (feedOrNull?: Element | null, prompt?: boolean) {
            if (!read() || !window.RposEscpos) { return false; }
            var feed = feedOrNull || document.querySelector('.radiance-printer-feed, [data-rpos-escpos]');
            var blocks = window.RposEscpos.readFeed(feed);
            if (!feed || !blocks || blocks.length === 0) { return false; }
            var sync = feed.classList.contains('radiance-printer-feed') ? syncStart() : null;
            try {
                var bytes = bytesFor(blocks, await logoBitmap(feed));
                await sendBytes(bytes, prompt !== false, undefined, function () {
                    if (sync) { sync.run(window.RposEscpos!.feedMs(bytes), window.RposEscpos!.paperMm(bytes)); }
                });
                if (sync) { sync.sent(); await sync.done; }
                return true;
            } catch (e) {
                if (sync) { sync.cancel(); }
                if (!refused(e)) { failed(e); }
                return false;
            }
        },
        /**
         * The click handlers' one line: direct when a printer is set, else (or if it fails) the page's window.print().
         * gesture: a tap is behind the call (the browser may ask which printer); false for a print at page load
         */
        print: function (gesture: boolean, done?: () => void) {
            var finish = function () { if (done) { done(); } };
            if (!read()) { window.print(); finish(); return; }
            window.RposPrinter!.printFeed(null, gesture).then(function (sent) { if (!sent) { window.print(); } finish(); });
        }
    };
})();
