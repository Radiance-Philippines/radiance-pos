/*
 * radiance-pos page behaviour, no framework: the live clock (the shop's PHP date format), the phone menu
 * toggle, and the dark-mode switch (the same localStorage key as OSPOS). HTMX does the rest.
 */
(function () {
    'use strict';
    var root = document.documentElement;

    // PHP date() letters the OSPOS formats use -> today's values
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var formatDate = function (format, d) {
        var h12 = d.getHours() % 12 || 12;
        var map = {
            d: pad(d.getDate()), j: String(d.getDate()), m: pad(d.getMonth() + 1), n: String(d.getMonth() + 1),
            Y: String(d.getFullYear()), y: String(d.getFullYear()).slice(-2),
            H: pad(d.getHours()), G: String(d.getHours()), h: pad(h12), g: String(h12),
            i: pad(d.getMinutes()), s: pad(d.getSeconds()), A: d.getHours() < 12 ? 'AM' : 'PM', a: d.getHours() < 12 ? 'am' : 'pm'
        };
        return format.replace(/[djmnYyHGhgisAa]/g, function (c) { return map[c]; });
    };
    // an image with a skeleton (the module icons): the grey placeholder goes once it has loaded, or failed to
    var settle = function (img) { img.classList.add('is-loaded'); };
    var settleAll = function (root) {
        Array.prototype.forEach.call((root || document).querySelectorAll('img[data-rpos-skeleton]:not(.is-loaded)'), function (img) {
            if (img.complete) { settle(img); }
        });
    };
    document.addEventListener('load', function (event) { if (event.target.matches && event.target.matches('img[data-rpos-skeleton]')) { settle(event.target); } }, true);
    document.addEventListener('error', function (event) { if (event.target.matches && event.target.matches('img[data-rpos-skeleton]')) { settle(event.target); } }, true);
    settleAll(document);
    document.addEventListener('htmx:afterSettle', function (event) { settleAll(event.target); });

    var clock = document.getElementById('liveclock');
    if (clock && clock.getAttribute('data-format')) {
        setInterval(function () { clock.textContent = formatDate(clock.getAttribute('data-format'), new Date()); }, 1000);
    }

    document.addEventListener('click', function (event) {
        var target = event.target && event.target.closest ? event.target : null;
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
            root.setAttribute('data-mode', next);
            theme.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
            try { localStorage.setItem('radiance-mode', next); } catch (e) {}
        }
    });
})();

// ---------------------------------------------------------------- − / + on a cart line's quantity (#53)
// owner, 2026-10-24: "qty add + and - buttons????". + one more, − one fewer (never below 1: a line goes with its trash
// button); a return line's negative quantity keeps its sign; decimals stay as many as typed. The line updates once,
// 0.4 s after the last tap (its <tbody> posts on "change"); ↑ / ↓ in the field step the same way.
(function () {
    'use strict';
    var timers = new WeakMap();
    var step = function (input, by) {
        var text = String(input.value || '').replace(/[,\s]/g, '');
        var num = parseFloat(text);
        if (isNaN(num)) { num = 0; }
        var sign = num < 0 || /^-/.test(text) ? -1 : 1;
        var places = (text.split('.')[1] || '').length;
        var size = Math.max(1, Math.round((Math.abs(num) + by) * Math.pow(10, places)) / Math.pow(10, places));
        input.value = (sign * size).toFixed(places);
        clearTimeout(timers.get(input));
        timers.set(input, setTimeout(function () {
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }, 400));
    };
    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('[data-rpos-step]');
        if (!btn) { return; }
        var input = btn.parentNode.querySelector('[data-rpos-stepper]');
        if (!input || input.disabled) { return; }
        e.preventDefault();
        step(input, parseInt(btn.getAttribute('data-rpos-step'), 10) || 0);
    });
    document.addEventListener('keydown', function (e) {
        if ((e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || !e.target.matches || !e.target.matches('[data-rpos-stepper]')) { return; }
        e.preventDefault();
        step(e.target, e.key === 'ArrowUp' ? 1 : -1);
    });
})();
