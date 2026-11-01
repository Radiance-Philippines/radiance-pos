/*
 * The time clock's QR (#173, #202): every [data-rpos-clock="<clock/qr address>"] shows its branch's QR, asked from the
 * server again before its 30-second window ends (the PC's own clock doesn't count), with the time and the bar: the
 * kiosk (modules/clock), the sign-in page's card and the top bar's Time clock dialog. A card inside a <dialog> runs only
 * while the dialog is open; [data-rpos-clock-open="<dialog id>"] opens it for 60 seconds with a countdown, then it
 * closes by itself (its Close button and Escape close it sooner). The QR is drawn by rpos-qr.js. ES5 for the Windows 7
 * PCs (Chrome 99/109).
 */
(function () {
    'use strict';

    var SHOWN = 60;

    function Clock(root) {
        this.root = root;
        this.box = root.querySelector('[data-rpos-qr]');
        this.bar = root.querySelector('[data-rpos-clock-bar]');
        this.time = root.querySelector('[data-rpos-clock-time]');
        this.off = root.querySelector('[data-rpos-clock-off]');
        this.left = 0;
        this.wait = null;
        this.tick = null;
        this.on = false;
    }

    Clock.prototype.draw = function () {
        if (this.bar) { this.bar.style.width = (100 * Math.max(0, this.left) / 30) + '%'; }
    };

    Clock.prototype.again = function (ms) {
        var self = this;
        clearTimeout(self.wait);
        self.wait = setTimeout(function () { self.ask(); }, ms);
    };

    Clock.prototype.ask = function () {
        var self = this;
        if (!self.on) { return; }
        var x = new XMLHttpRequest();
        x.open('GET', self.root.getAttribute('data-rpos-clock'), true);
        x.onload = function () {
            if (!self.on) { return; }
            var r = null;
            try { r = JSON.parse(x.responseText); } catch (e) {}
            if (x.status === 403) {
                // this PC is no longer a time clock: the kiosk reloads (its page then says so), a card goes away
                if (self.root.hasAttribute('data-rpos-clock-reload')) { window.location.reload(); return; }
                self.stop();
                self.root.hidden = true;
                return;
            }
            if (x.status !== 200 || !r || !r.ok) {
                if (self.off) { self.off.hidden = false; }
                self.again(10000);
                return;
            }
            if (self.off) { self.off.hidden = true; }
            self.box.setAttribute('data-rpos-qr', r.qr);
            if (self.time) { self.time.textContent = r.time; }
            self.left = r.left;
            self.draw();
            self.again(Math.max(1, self.left) * 1000 + 300);
        };
        x.onerror = function () {
            if (!self.on) { return; }
            if (self.off) { self.off.hidden = false; }
            self.again(10000);
        };
        x.send();
    };

    Clock.prototype.start = function () {
        var self = this;
        if (self.on) { return; }
        self.on = true;
        self.tick = setInterval(function () {
            if (self.left > 0) { self.left -= 1; self.draw(); }
        }, 1000);
        self.ask();
    };

    Clock.prototype.stop = function () {
        this.on = false;
        clearTimeout(this.wait);
        clearInterval(this.tick);
    };

    function dialogOf(el) {
        for (var p = el.parentNode; p; p = p.parentNode) {
            if (p.tagName === 'DIALOG') { return p; }
        }
        return null;
    }

    function init() {
        var roots = document.querySelectorAll('[data-rpos-clock]');
        for (var i = 0; i < roots.length; i++) {
            if (roots[i].rposClock) { continue; }
            roots[i].rposClock = new Clock(roots[i]);
            if (!dialogOf(roots[i])) { roots[i].rposClock.start(); }
        }
    }

    // the top bar's Time clock (#202): its dialog for 60 seconds, then back to what the person was doing
    document.addEventListener('click', function (event) {
        var target = event.target;
        var closer = target.closest ? target.closest('[data-rpos-clock-close]') : null;
        if (closer) {
            var open = dialogOf(closer);
            if (open) { open.close(); }
            return;
        }
        var opener = target.closest ? target.closest('[data-rpos-clock-open]') : null;
        if (!opener) { return; }
        var dialog = document.getElementById(opener.getAttribute('data-rpos-clock-open'));
        if (!dialog || dialog.open || typeof dialog.showModal !== 'function') { return; }
        init();
        var root = dialog.querySelector('[data-rpos-clock]');
        var count = dialog.querySelector('[data-rpos-clock-left]');
        var left = SHOWN;
        var say = function () {
            if (count) { count.textContent = count.getAttribute('data-rpos-clock-left').replace('%1', String(left)); }
        };
        say();
        dialog.showModal();
        if (root && root.rposClock) { root.hidden = false; root.rposClock.start(); }
        var timer = setInterval(function () {
            left -= 1;
            say();
            if (left <= 0) { dialog.close(); }
        }, 1000);
        var closed = function () {
            clearInterval(timer);
            if (root && root.rposClock) { root.rposClock.stop(); }
            dialog.removeEventListener('close', closed);
            if (opener.focus) { opener.focus(); }
        };
        dialog.addEventListener('close', closed);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
