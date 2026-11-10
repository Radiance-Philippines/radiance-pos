/*
 * The time clock's QR (#173, #202): every [data-rpos-clock="<clock/qr address>"] shows its branch's QR, asked from the
 * server again before its 30-second window ends (the PC's own clock doesn't count), with the time and the bar: the
 * kiosk (modules/clock), the sign-in page's card and the top bar's Time clock dialog. A card inside a <dialog> runs only
 * while the dialog is open; [data-rpos-clock-open="<dialog id>"] opens it for 60 seconds with a countdown, then it
 * closes by itself (its Close button and Escape close it sooner). The QR is drawn by rpos-qr.js. ES5 for the Windows 7
 * PCs (Chrome 99/109).
 */
/** A time clock's card ([data-rpos-clock]): the QR's box, its bar, time and "off" note, and its own timers */
interface Clock {
    root: HTMLElement;
    box: Element;
    bar: HTMLElement | null;
    time: Element | null;
    off: HTMLElement | null;
    /** seconds left in the QR's window */
    left: number;
    wait: number | null;
    tick: number | null;
    on: boolean;
    draw(): void;
    again(ms: number): void;
    ask(): void;
    start(): void;
    stop(): void;
}
/** Clock is a constructor function: new makes a Clock */
interface ClockConstructor {
    (this: Clock, root: HTMLElement): void;
    new (root: HTMLElement): Clock;
}
/** A card's element, with its Clock once started */
interface ClockRoot extends HTMLElement {
    rposClock?: Clock;
}
/** What [data-rpos-clock-open] is taken for: an element, given the focus back if it can take it */
type Opener = Element & { focus?: HTMLElement['focus'] };
/** clock/qr's answer (modules/clock/Clock.php) */
type ClockAnswer = { ok: true; qr: string; left: number; time: string } | { ok: false; error?: string };

(function () {
    'use strict';

    var SHOWN = 60;

    function Clock(this: Clock, root: HTMLElement) {
        this.root = root;
        this.box = root.querySelector('[data-rpos-qr]')!;
        this.bar = root.querySelector('[data-rpos-clock-bar]');
        this.time = root.querySelector('[data-rpos-clock-time]');
        this.off = root.querySelector('[data-rpos-clock-off]');
        this.left = 0;
        this.wait = null;
        this.tick = null;
        this.on = false;
    }

    Clock.prototype.draw = function (this: Clock) {
        if (this.bar) { this.bar.style.width = (100 * Math.max(0, this.left) / 30) + '%'; }
    };

    Clock.prototype.again = function (this: Clock, ms: number) {
        var self = this;
        // null before the first: clearTimeout(null) does nothing
        clearTimeout(self.wait!);
        self.wait = setTimeout(function () { self.ask(); }, ms);
    };

    Clock.prototype.ask = function (this: Clock) {
        var self = this;
        if (!self.on) { return; }
        var x = new XMLHttpRequest();
        x.open('GET', self.root.getAttribute('data-rpos-clock')!, true);
        x.onload = function () {
            if (!self.on) { return; }
            var r: ClockAnswer | null = null;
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

    Clock.prototype.start = function (this: Clock) {
        var self = this;
        if (self.on) { return; }
        self.on = true;
        self.tick = setInterval(function () {
            if (self.left > 0) { self.left -= 1; self.draw(); }
        }, 1000);
        self.ask();
    };

    Clock.prototype.stop = function (this: Clock) {
        this.on = false;
        // null when it never started: clearTimeout(null) and clearInterval(null) do nothing
        clearTimeout(this.wait!);
        clearInterval(this.tick!);
    };

    function dialogOf(el: Element) {
        for (var p = el.parentNode; p; p = p.parentNode) {
            if ((p as Element).tagName === 'DIALOG') { return p as HTMLDialogElement; }
        }
        return null;
    }

    function init() {
        var roots = document.querySelectorAll<ClockRoot>('[data-rpos-clock]');
        for (var i = 0; i < roots.length; i++) {
            if (roots[i].rposClock) { continue; }
            roots[i].rposClock = new (Clock as ClockConstructor)(roots[i]);
            if (!dialogOf(roots[i])) { roots[i].rposClock!.start(); }
        }
    }

    // the top bar's Time clock (#202): its dialog for 60 seconds, then back to what the person was doing
    document.addEventListener('click', function (event) {
        var target = event.target as Element;
        var closer = target.closest ? target.closest('[data-rpos-clock-close]') : null;
        if (closer) {
            var open = dialogOf(closer);
            if (open) { open.close(); }
            return;
        }
        var opener = target.closest ? target.closest<Opener>('[data-rpos-clock-open]') : null;
        if (!opener) { return; }
        var dialog = document.getElementById(opener.getAttribute('data-rpos-clock-open')!) as HTMLDialogElement | null;
        if (!dialog || dialog.open || typeof dialog.showModal !== 'function') { return; }
        init();
        var root = dialog.querySelector<ClockRoot>('[data-rpos-clock]');
        var count = dialog.querySelector('[data-rpos-clock-left]');
        var left = SHOWN;
        var say = function () {
            if (count) { count.textContent = count.getAttribute('data-rpos-clock-left')!.replace('%1', String(left)); }
        };
        say();
        dialog.showModal();
        if (root && root.rposClock) { root.hidden = false; root.rposClock.start(); }
        var timer = setInterval(function () {
            left -= 1;
            say();
            if (left <= 0) { dialog!.close(); }
        }, 1000);
        var closed = function () {
            clearInterval(timer);
            if (root && root.rposClock) { root.rposClock.stop(); }
            dialog!.removeEventListener('close', closed);
            if (opener!.focus) { opener!.focus(); }
        };
        dialog.addEventListener('close', closed);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
