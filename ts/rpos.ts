/*
 * radiance-pos page behaviour, no framework: the live clock (the shop's PHP date format), the phone menu
 * toggle, the dark-mode switch (localStorage "radiance-mode"), and money boxes that start at zero (#149).
 * HTMX does the rest.
 */
(function () {
    'use strict';
    // the notice bars seen in full (localStorage rpos-notices-seen): this sign-in's (at), by name
    interface NoticesSeen { at: string; seen: Record<string, number> }
    var root = document.documentElement;

    // PHP date() letters the shop's formats use -> today's values
    var pad = function (n: number) { return (n < 10 ? '0' : '') + n; };
    var formatDate = function (format: string, d: Date) {
        var h12 = d.getHours() % 12 || 12;
        var map: Record<string, string> = {
            d: pad(d.getDate()), j: String(d.getDate()), m: pad(d.getMonth() + 1), n: String(d.getMonth() + 1),
            Y: String(d.getFullYear()), y: String(d.getFullYear()).slice(-2),
            H: pad(d.getHours()), G: String(d.getHours()), h: pad(h12), g: String(h12),
            i: pad(d.getMinutes()), s: pad(d.getSeconds()), A: d.getHours() < 12 ? 'AM' : 'PM', a: d.getHours() < 12 ? 'am' : 'pm'
        };
        return format.replace(/[djmnYyHGhgisAa]/g, function (c: string) { return map[c]; });
    };
    // an image with a skeleton (an item picture; the module icons are drawn inline since #115): the grey placeholder goes once it has loaded, or failed to
    var settle = function (img: HTMLImageElement) { img.classList.add('is-loaded'); };
    var settleAll = function (root: Document | Element | null) {
        Array.prototype.forEach.call((root || document).querySelectorAll('img[data-rpos-skeleton]:not(.is-loaded)'), function (img: HTMLImageElement) {
            if (img.complete) { settle(img); }
        });
    };
    document.addEventListener('load', function (event) { if ((event.target as Element).matches && (event.target as Element).matches('img[data-rpos-skeleton]')) { settle(event.target as HTMLImageElement); } }, true);
    document.addEventListener('error', function (event) { if ((event.target as Element).matches && (event.target as Element).matches('img[data-rpos-skeleton]')) { settle(event.target as HTMLImageElement); } }, true);
    document.addEventListener('htmx:afterSettle', function (event) { settleAll(event.target as Element); });

    // now and on every page swapped in (#222, public/js/rpos-boost.js): its pictures, and the record a notice's button
    // opened (#207: data-rpos-focus, ringed by rpos-notices.css), to the middle of the screen with the keyboard's place
    window.rposPage(function (root) {
        settleAll(root);
        var focused = (root || document).querySelector<HTMLElement>('[data-rpos-focus]');
        if (focused) {
            focused.scrollIntoView({ block: 'center' });
            if (focused.focus) { focused.focus({ preventScroll: true }); }
        }
    });

    var clock = document.getElementById('liveclock');
    if (clock && clock.getAttribute('data-format')) {
        setInterval(function () { clock!.textContent = formatDate(clock!.getAttribute('data-format')!, new Date()); }, 1000);
    }

    // the notice bars on a touch screen (#246; owner, 2026-11-08: "over load naman sa information ... lalo na sa android
    // tablet"; dialog "Notices on every page"): each shows in full once a sign-in, then folds into a small dot that opens
    // it again. The unpaid balance stays in full (money owed). Seen ones kept for this sign-in only (its CSRF token)
    var NOTICES = [['#rpos-register-machine-notice', 'machine', 'warning'], ['.rpos-setup-banner', 'setup', 'warning'],
        ['.radiance-linked-notice', 'linked', 'info'], ['.rpos-demo-bar', 'demo', 'warning']];
    var noticeTouch = window.matchMedia ? window.matchMedia('(max-width: 767px), (hover: none) and (pointer: coarse)') : null;
    var signIn = function () { var m = document.querySelector('meta[name="csrf-token"]'); return m ? (m.getAttribute('content') || '').slice(0, 16) : ''; };
    var seenNotices = function (): NoticesSeen {
        try { var s: NoticesSeen = JSON.parse(window.localStorage.getItem('rpos-notices-seen') || '{}'); return s.at === signIn() ? s : { at: signIn(), seen: {} }; } catch (e) { return { at: signIn(), seen: {} }; }
    };
    var foldNotices = function () {
        if (!noticeTouch || !noticeTouch.matches || signIn() === '') { return; }
        var state = seenNotices();
        NOTICES.forEach(function (n) {
            var bar = document.querySelector<HTMLElement & { rposFold?: boolean }>(n[0]);
            if (!bar || bar.rposFold) { return; }
            bar.rposFold = true;
            if (!state.seen[n[1]]) {
                state.seen[n[1]] = 1;
                try { window.localStorage.setItem('rpos-notices-seen', JSON.stringify(state)); } catch (e) {}
                return;
            }
            var dot = document.createElement('button');
            dot.type = 'button';
            dot.className = 'rpos-fold-dot is-' + n[2];
            dot.setAttribute('aria-expanded', 'false');
            dot.setAttribute('aria-label', bar.textContent.replace(/\s+/g, ' ').trim().slice(0, 140));
            dot.title = dot.getAttribute('aria-label')!;
            dot.innerHTML = '<span class="glyphicon glyphicon-' + (n[2] === 'info' ? 'info-sign' : 'exclamation-sign') + '" aria-hidden="true"></span>';
            bar.classList.add('rpos-folded');
            bar.parentNode!.insertBefore(dot, bar);
            dot.addEventListener('click', function () { dot.setAttribute('aria-expanded', bar!.classList.toggle('rpos-folded') ? 'false' : 'true'); });
        });
    };
    if (window.rposPage) { window.rposPage(foldNotices); } else if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', foldNotices); } else { foldNotices(); }
    document.addEventListener('htmx:afterSettle', foldNotices);

    // an item box's focus on a touch screen (#239; owner, 2026-11-07, on his tablet: the keyboard covered half the
    // register at every draw; dialog "Keyboard kapag tinap lang"): the box still takes the focus, so a Bluetooth / USB
    // scanner types into it, but the on-screen keyboard stays down (inputmode none) until the cashier taps the box. A
    // screen with a mouse focuses as before. rpos-sales.js and rpos-receivings.js call it on every draw.
    var coarse = window.matchMedia ? window.matchMedia('(pointer: coarse)') : { matches: false };
    window.rposQuietFocus = function (input, options) {
        if (!input) { return; }
        if (coarse.matches && document.activeElement !== input) {
            if (!input.hasAttribute('data-rpos-quiet')) { input.setAttribute('data-rpos-quiet', input.getAttribute('inputmode') || ''); }
            input.setAttribute('inputmode', 'none');
        }
        input.focus(options);
    };
    // the cashier taps the box: its own keyboard again (the tap raises it)
    document.addEventListener('pointerdown', function (event) {
        var input = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-quiet]') : null;
        if (!input) { return; }
        var mode = input.getAttribute('data-rpos-quiet');
        input.removeAttribute('data-rpos-quiet');
        if (mode) { input.setAttribute('inputmode', mode); } else { input.removeAttribute('inputmode'); }
    }, true);

    document.addEventListener('click', function (event) {
        var target = event.target && (event.target as Element).closest ? event.target as Element : null;
        if (!target) { return; }
        var toggle = target.closest('[data-rpos-toggle]');
        if (toggle) {
            var selector = toggle.getAttribute('data-rpos-toggle');
            var panel = selector ? document.querySelector(selector) : null;
            if (panel) {
                var open = panel.classList.toggle('in');
                toggle.classList.toggle('collapsed', !open);
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            }
        }
        var theme = target.closest('[data-theme-toggle]');
        if (theme) {
            var next = root.getAttribute('data-mode') === 'dark' ? 'light' : 'dark';
            var commit = function () {
                root.setAttribute('data-mode', next);
                theme!.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
                try { localStorage.setItem('radiance-mode', next); } catch (e) {}
            };
            switchMode(theme, commit);
        }
    });

    // the new mode grows out of the button in a circle (#221, as radianceph.com's theme button; ANIMATION_BLUEPRINT.md
    // rules 17 and 18). Only where the browser has view transitions (Chrome 111+) and motion is wanted: the cashier PCs'
    // Chrome 99 / 109 change at once, as before, and the button's moon and sun still cross-fade (rpos-motion.css)
    var switchMode = function (from: Element, commit: () => void) {
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (typeof document.startViewTransition !== 'function' || reduce || !root.animate) { commit(); return; }
        var r = from.getBoundingClientRect();
        var x = r.left + r.width / 2;
        var y = r.top + r.height / 2;
        var radius = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
        root.setAttribute('data-rpos-switching', '');
        var done = function () { root.removeAttribute('data-rpos-switching'); };
        var vt: ViewTransition;
        try { vt = document.startViewTransition(commit); } catch (e) { done(); commit(); return; }
        vt.ready.then(function () {
            root.animate(
                { clipPath: ['circle(0px at ' + x + 'px ' + y + 'px)', 'circle(' + radius + 'px at ' + x + 'px ' + y + 'px)'] },
                { duration: 600, easing: 'cubic-bezier(.2, .8, .2, 1)', pseudoElement: '::view-transition-new(root)' }
            );
        }).catch(function () {});
        vt.finished.then(done, done);
    };
})();

// ---------------------------------------------------------------- − / + on a cart line's quantity (#53)
// owner, 2026-10-24: "qty add + and - buttons????". + one more, − one fewer (never below 1: a line goes with its trash
// button); a return line's negative quantity keeps its sign; decimals stay as many as typed. The line updates once,
// 0.4 s after the last tap (its <tbody> posts on "change"); ↑ / ↓ in the field step the same way.
(function () {
    'use strict';
    var timers = new WeakMap<HTMLInputElement, number>();
    var step = function (input: HTMLInputElement, by: number) {
        var text = String(input.value || '').replace(/[,\s]/g, '');
        var num = parseFloat(text);
        if (isNaN(num)) { num = 0; }
        var places = (text.split('.')[1] || '').length;
        var round = function (v: number) { return Math.round(v * Math.pow(10, places)) / Math.pow(10, places); };
        if (input.getAttribute('data-rpos-stepper') === 'delta') {
            // an amount to add or (below 0) to take away: plain steps, through 0 (Update Inventory)
            input.value = round(num + by).toFixed(places);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            return;
        }
        var sign = num < 0 || /^-/.test(text) ? -1 : 1;
        var size = Math.max(1, round(Math.abs(num) + by));
        input.value = (sign * size).toFixed(places);
        clearTimeout(timers.get(input));
        timers.set(input, setTimeout(function () {
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }, 400));
    };
    document.addEventListener('click', function (e) {
        var btn = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-step]');
        if (!btn) { return; }
        var input = btn.hasAttribute('data-rpos-step-for') ? document.querySelector<HTMLInputElement>(btn.getAttribute('data-rpos-step-for')!) : btn.parentNode!.querySelector<HTMLInputElement>('[data-rpos-stepper]');
        if (!input || input.disabled) { return; }
        e.preventDefault();
        step(input, parseInt(btn.getAttribute('data-rpos-step')!, 10) || 0);
    });
    document.addEventListener('keydown', function (e) {
        if ((e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || !(e.target as Element).matches || !(e.target as Element).matches('[data-rpos-stepper]')) { return; }
        e.preventDefault();
        step(e.target as HTMLInputElement, e.key === 'ArrowUp' ? 1 : -1);
    });

    // Update Inventory: the quantity it will be, as the amount is typed or stepped (the location's quantity + it)
    var newTotal = function (input: HTMLInputElement) {
        var out = document.querySelector(input.getAttribute('data-rpos-new-total')!);
        var form = input.form;
        var select = form && form.querySelector<HTMLSelectElement>('[data-rpos-quantities]');
        if (!out || !select) { return; }
        var map: Record<string, string> = {};
        try { map = JSON.parse(select.getAttribute('data-rpos-quantities') || '{}'); } catch (err) { map = {}; }
        var now = parseFloat(String(map[select.value] || '0').replace(/[,\s]/g, '')) || 0;
        var text = String(input.value || '').replace(/[,\s]/g, '');
        var add = parseFloat(text);
        if (text === '' || isNaN(add)) { out.textContent = ''; return; }
        var places = Math.max((text.split('.')[1] || '').length, (String(map[select.value] || '').split('.')[1] || '').length);
        out.textContent = (out.getAttribute('data-label') || '%1').replace('%1', (now + add).toFixed(places));
        out.classList.toggle('is-negative', now + add < 0);
    };
    document.addEventListener('input', function (e) {
        if ((e.target as Element).matches && (e.target as Element).matches('[data-rpos-new-total]')) { newTotal(e.target as HTMLInputElement); }
    });
    document.addEventListener('change', function (e) {
        if ((e.target as Element).matches && (e.target as Element).matches('[data-rpos-quantities]')) {
            var input = (e.target as HTMLSelectElement).form && (e.target as HTMLSelectElement).form!.querySelector<HTMLInputElement>('[data-rpos-new-total]');
            if (input) { setTimeout(function () { newTotal(input!); }, 0); }
        }
    });
    // a money box holding only zero (a new gift card's value, an expense's amount: 0.00, #149) empties as one goes into
    // it, so typing 500 makes 500 and not 0.00500 (refused: "at most 2 decimals"); left empty, it gets its 0.00 back.
    // Nothing else typed is touched; no input event, so nothing is sent while it happens.
    var zeroLike = /^\s*0+(?:[.,]0+)?\s*$/;
    document.addEventListener('focusin', function (e) {
        var el = e.target as HTMLInputElement | null;
        if (!el || el.tagName !== 'INPUT' || el.getAttribute('inputmode') !== 'decimal' || el.readOnly || el.disabled || !zeroLike.test(el.value)) { return; }
        el.setAttribute('data-rpos-was', el.value);
        if (!el.getAttribute('placeholder')) { el.setAttribute('placeholder', el.value); }
        el.value = '';
    });
    document.addEventListener('focusout', function (e) {
        var el = e.target as HTMLInputElement | null;
        if (!el || !el.hasAttribute || !el.hasAttribute('data-rpos-was')) { return; }
        if (el.value.trim() === '') { el.value = el.getAttribute('data-rpos-was')!; }
        el.removeAttribute('data-rpos-was');
    });
})();
