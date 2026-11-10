/*
 * A QR code drawn in the page (Refer & earn's link #171, a phone's link #172, the time clock #173): every
 * <div data-rpos-qr="<text>"> gets an SVG of it, on load and in whatever HTMX puts in later, again when the text
 * changes (data-rpos-qr is watched). Cells are filled whole with softened corners (the owner is "allergic to sharp
 * things"; jsQR reads it at 1x and 3x), error correction M, a quiet zone of 2; public/js/lib/qrcode.js
 * (qrcode-generator 2.0.4, MIT) makes the code.
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES5.
 */
// setAttribute takes a number too: the DOM makes it its text ("6", "1.8")
interface SvgShape extends Element {
    setAttribute(qualifiedName: string, value: string | number): void;
}

(function () {
    'use strict';

    var SVG = 'http://www.w3.org/2000/svg';

    function qr(box: Element) {
        if (box.getAttribute('data-rpos-qr-drawn') === box.getAttribute('data-rpos-qr')) { return; }
        if (typeof window.qrcode !== 'function') { return; }
        var code = window.qrcode(0, 'M');
        code.addData(box.getAttribute('data-rpos-qr')!, 'Byte');
        code.make();
        var n = code.getModuleCount();
        var quiet = 2;
        var size = n + quiet * 2;
        var svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var finder = function (r: number, c: number) {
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
            var ring = document.createElementNS(SVG, 'rect') as SvgShape;
            ring.setAttribute('x', ex + 0.5);
            ring.setAttribute('y', ey + 0.5);
            ring.setAttribute('width', 6);
            ring.setAttribute('height', 6);
            ring.setAttribute('rx', 1.8);
            ring.setAttribute('fill', 'none');
            ring.setAttribute('stroke', '#0f172a');
            ring.setAttribute('stroke-width', 1);
            svg.appendChild(ring);
            var dot = document.createElementNS(SVG, 'rect') as SvgShape;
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
        box.setAttribute('data-rpos-qr-drawn', box.getAttribute('data-rpos-qr')!);
    }

    function all(root: Document | Element) {
        var boxes = (root || document).querySelectorAll('[data-rpos-qr]');
        for (var i = 0; i < boxes.length; i++) { qr(boxes[i]); }
    }
    window.rposQr = qr;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { all(document); });
    } else {
        all(document);
    }
    document.addEventListener('htmx:load', function (e) { all(e.target as Element); });
    if (window.MutationObserver) {
        new MutationObserver(function (changes) {
            for (var i = 0; i < changes.length; i++) {
                if (changes[i].type === 'attributes' && (changes[i].target as Element).hasAttribute('data-rpos-qr')) { qr(changes[i].target as Element); }
            }
        }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['data-rpos-qr'] });
    }
}());
