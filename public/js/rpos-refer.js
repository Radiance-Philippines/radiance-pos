/*
 * Refer & earn (#171, modules/refer/views/page.php): Copy puts the link on the clipboard (or selects it where the
 * clipboard is refused), Share opens the phone's share sheet where there is one (the button stays hidden elsewhere),
 * and the link's QR is drawn with softened corners (the owner is "allergic to sharp things"; each cell is filled whole,
 * so cameras read it as any QR) with public/js/lib/qrcode.js (qrcode-generator 2.0.4, MIT), error correction M, a quiet zone of 2.
 *
 *   <input data-rpos-refer-url>  <button data-rpos-refer-copy data-rpos-refer-copied="…">
 *   <button data-rpos-refer-share data-rpos-refer-share-text="…" hidden>  <div data-rpos-refer-qr="<link>">
 *
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES5, no :has().
 */
(function () {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg';

    function qr(box) {
        if (typeof window.qrcode !== 'function') { return; }
        var code = window.qrcode(0, 'M');
        code.addData(box.getAttribute('data-rpos-refer-qr'), 'Byte');
        code.make();
        var n = code.getModuleCount();
        var quiet = 2;
        var size = n + quiet * 2;
        var svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var finder = function (r, c) {
            return (r < 7 && c < 7) || (r < 7 && c >= n - 7) || (r >= n - 7 && c < 7);
        };
        var path = '';
        for (var r = 0; r < n; r++) {
            for (var c = 0; c < n; c++) {
                if (finder(r, c) || !code.isDark(r, c)) { continue; }
                // the whole cell (a hair over, so neighbours join into one bar with no seam), its corners softened:
                // separate dots with gaps between them are not read by every camera (jsQR missed them at 3x)
                var x = c + quiet - 0.01;
                var y = r + quiet - 0.01;
                path += 'M' + (x + 0.22) + ' ' + y + 'h0.58a0.22 0.22 0 0 1 0.22 0.22v0.58a0.22 0.22 0 0 1-0.22 0.22h-0.58a0.22 0.22 0 0 1-0.22-0.22v-0.58a0.22 0.22 0 0 1 0.22-0.22z';
            }
        }
        var dots = document.createElementNS(SVG, 'path');
        dots.setAttribute('d', path);
        dots.setAttribute('fill', '#0f172a');
        svg.appendChild(dots);
        // the three corner eyes: a rounded ring and a rounded centre each
        var eyes = [[0, 0], [0, n - 7], [n - 7, 0]];
        for (var i = 0; i < eyes.length; i++) {
            var ex = eyes[i][1] + quiet;
            var ey = eyes[i][0] + quiet;
            var ring = document.createElementNS(SVG, 'rect');
            ring.setAttribute('x', ex + 0.5);
            ring.setAttribute('y', ey + 0.5);
            ring.setAttribute('width', 6);
            ring.setAttribute('height', 6);
            ring.setAttribute('rx', 1.8);
            ring.setAttribute('fill', 'none');
            ring.setAttribute('stroke', '#0f172a');
            ring.setAttribute('stroke-width', 1);
            svg.appendChild(ring);
            var dot = document.createElementNS(SVG, 'rect');
            dot.setAttribute('x', ex + 2);
            dot.setAttribute('y', ey + 2);
            dot.setAttribute('width', 3);
            dot.setAttribute('height', 3);
            dot.setAttribute('rx', 1);
            dot.setAttribute('fill', '#0f172a');
            svg.appendChild(dot);
        }
        box.innerHTML = '';
        box.appendChild(svg);
    }

    function copied(button) {
        var label = button.getAttribute('data-rpos-refer-copied');
        if (window.rposToast && label) {
            window.rposToast(label, 'success');
            return;
        }
        var before = button.innerHTML;
        button.textContent = label;
        setTimeout(function () { button.innerHTML = before; }, 1800);
    }

    function copy(button, input) {
        var text = input.value;
        var fallback = function () {
            input.focus();
            input.select();
            try {
                if (document.execCommand('copy')) { copied(button); }
            } catch (e) { /* selected: the person copies it */ }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { copied(button); }, fallback);
        } else {
            fallback();
        }
    }

    function init() {
        var root = document.querySelector('[data-rpos-refer]');
        if (!root) { return; }
        var input = root.querySelector('[data-rpos-refer-url]');
        var boxes = root.querySelectorAll('[data-rpos-refer-qr]');
        for (var i = 0; i < boxes.length; i++) { qr(boxes[i]); }
        var copyButton = root.querySelector('[data-rpos-refer-copy]');
        if (copyButton && input) {
            copyButton.addEventListener('click', function () { copy(copyButton, input); });
            input.addEventListener('focus', function () { input.select(); });
        }
        var share = root.querySelector('[data-rpos-refer-share]');
        if (share && input && navigator.share) {
            share.hidden = false;
            share.addEventListener('click', function () {
                navigator.share({ title: document.title, text: share.getAttribute('data-rpos-refer-share-text'), url: input.value })['catch'](function () { /* closed */ });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
