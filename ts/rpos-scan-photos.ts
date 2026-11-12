/*
 * The item form's "Photos for the scan" (#337, step A #338, modules/items/views/scan_photos.php). A photo taken in a
 * slot is shrunk here first (at most EDGE px on its long side, JPEG, upright as the camera held it), then its slot's form
 * posts it (htmx, the custom rpos-scan-photo-ready trigger); the section comes back with it. While it goes: the slot
 * turns busy, "Still saving" after SLOW_MS. Not sent, or refused without the section back: the slot as it was, and the
 * toast says it once (ts/rpos-toast.ts: the server's own words, else the section's data-rpos-failed). Offline: the
 * buttons wait, a line says why. The section's own <script> loads this once (the flag).
 */
(function () {
    'use strict';
    if (window.rposScanPhotos) { return; }
    window.rposScanPhotos = true;

    /** the long side the server keeps (Item_scan_photos::EDGE) */
    var EDGE = 640;
    var SLOW_MS = 8000;
    /** a slot's form => its photo, shrunk, to send instead of the camera's own */
    var shrunk = new WeakMap<HTMLFormElement, File>();
    var slow = new WeakMap<HTMLElement, number>();

    var section = function (): HTMLElement | null { return document.getElementById('rpos_scan_photos'); };
    var text = function (name: string): string { var s = section(); return (s && s.getAttribute('data-rpos-scan-' + name)) || ''; };

    var error = function (message: string) {
        var s = section();
        var box = s && s.querySelector<HTMLElement>('[data-rpos-scan-error]');
        var line = box && box.querySelector<HTMLElement>('[data-rpos-scan-error-text]');
        if (!box || !line) { return; }
        line.textContent = message;
        box.hidden = message === '';
    };

    var busy = function (slot: HTMLElement, on: boolean) {
        slot.classList.toggle('is-busy', on);
        slot.setAttribute('aria-busy', on ? 'true' : 'false');
        var status = slot.querySelector<HTMLElement>('[data-rpos-scan-status]');
        if (status) { status.textContent = on ? text('sending') : ''; }
        var timer = slow.get(slot);
        if (timer) { clearTimeout(timer); slow.delete(slot); }
        if (on) {
            slow.set(slot, window.setTimeout(function () {
                if (status && slot.classList.contains('is-busy')) { status.textContent = text('slow'); }
            }, SLOW_MS));
        }
    };

    var offline = function () {
        var s = section();
        if (!s) { return; }
        var off = navigator.onLine === false;
        s.classList.toggle('is-offline', off);
        var note = s.querySelector<HTMLElement>('[data-rpos-scan-offline]');
        if (note) { note.hidden = !off; }
        s.querySelectorAll<HTMLInputElement>('[data-rpos-scan-input]').forEach(function (input) { input.disabled = off; });
    };

    /** The photo at most EDGE px, as a JPEG (the original when the browser can't read it: the server checks it anyway) */
    var shrink = function (file: File): Promise<File> {
        return new Promise(function (resolve) {
            if (!/^image\//.test(file.type)) { resolve(file); return; }
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(url);
                var w = img.naturalWidth;
                var h = img.naturalHeight;
                var canvas = document.createElement('canvas');
                var ctx = canvas.getContext('2d');
                if (!w || !h || !ctx) { resolve(file); return; }
                var scale = Math.min(1, EDGE / Math.max(w, h));
                canvas.width = Math.max(1, Math.round(w * scale));
                canvas.height = Math.max(1, Math.round(h * scale));
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                // an <img> is drawn upright as the camera's EXIF says (Chrome 81 and later)
                ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(function (blob) {
                    resolve(blob ? new File([blob], 'scan.jpg', { type: 'image/jpeg' }) : file);
                }, 'image/jpeg', 0.9);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    };

    var slotOf = function (elt: Element | null | undefined): HTMLElement | null {
        return elt && elt.closest ? elt.closest<HTMLElement>('#rpos_scan_photos [data-rpos-scan-slot]') : null;
    };

    document.addEventListener('change', function (e) {
        var input = e.target as HTMLInputElement | null;
        if (!input || !input.matches || !input.matches('[data-rpos-scan-input]')) { return; }
        var form = input.closest<HTMLFormElement>('form[data-rpos-scan-form]');
        var slot = slotOf(input);
        var file = input.files && input.files[0];
        if (!form || !slot || !file || !window.htmx) { return; }
        if (navigator.onLine === false) {
            input.value = '';
            offline();
            return;
        }
        error('');
        busy(slot, true);
        shrink(file).then(function (small) {
            shrunk.set(form!, small);
            htmx.trigger(form!, 'rpos-scan-photo-ready');
        });
    });

    // the shrunk photo is the one sent
    document.addEventListener('htmx:configRequest', function (event) {
        var elt = event.detail.elt;
        if (!(elt instanceof HTMLFormElement) || !elt.hasAttribute('data-rpos-scan-form')) { return; }
        var small = shrunk.get(elt);
        if (small && event.detail.parameters) {
            event.detail.parameters.photo = small;
        }
        shrunk.delete(elt);
    });

    // a Remove pressed: its slot waits too
    document.addEventListener('htmx:beforeRequest', function (event) {
        var slot = slotOf(event.detail.elt);
        if (slot && !slot.classList.contains('is-busy')) { busy(slot, true); }
    });

    // not sent (the internet) or refused (an expired form, a photo already removed): the slot as it was; the toast says why
    var failed = function (event: CustomEvent<RposHtmxDetail>) {
        var slot = slotOf(event.detail.elt);
        if (!slot) { return; }
        busy(slot, false);
        var input = slot.querySelector<HTMLInputElement>('[data-rpos-scan-input]');
        if (input) { input.value = ''; }
        offline();
    };
    document.addEventListener('htmx:sendError', failed);
    document.addEventListener('htmx:responseError', failed);

    document.addEventListener('htmx:afterSettle', function () { offline(); });
    window.addEventListener('online', offline);
    window.addEventListener('offline', offline);
    offline();
})();
