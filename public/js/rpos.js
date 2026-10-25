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
    // an image with a skeleton (an item picture; the module icons are drawn inline since #115): the grey placeholder goes once it has loaded, or failed to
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
        var places = (text.split('.')[1] || '').length;
        var round = function (v) { return Math.round(v * Math.pow(10, places)) / Math.pow(10, places); };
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
        var btn = e.target.closest && e.target.closest('[data-rpos-step]');
        if (!btn) { return; }
        var input = btn.hasAttribute('data-rpos-step-for') ? document.querySelector(btn.getAttribute('data-rpos-step-for')) : btn.parentNode.querySelector('[data-rpos-stepper]');
        if (!input || input.disabled) { return; }
        e.preventDefault();
        step(input, parseInt(btn.getAttribute('data-rpos-step'), 10) || 0);
    });
    document.addEventListener('keydown', function (e) {
        if ((e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || !e.target.matches || !e.target.matches('[data-rpos-stepper]')) { return; }
        e.preventDefault();
        step(e.target, e.key === 'ArrowUp' ? 1 : -1);
    });

    // Update Inventory: the quantity it will be, as the amount is typed or stepped (the location's quantity + it)
    var newTotal = function (input) {
        var out = document.querySelector(input.getAttribute('data-rpos-new-total'));
        var form = input.form;
        var select = form && form.querySelector('[data-rpos-quantities]');
        if (!out || !select) { return; }
        var map = {};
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
        if (e.target.matches && e.target.matches('[data-rpos-new-total]')) { newTotal(e.target); }
    });
    document.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches('[data-rpos-quantities]')) {
            var input = e.target.form && e.target.form.querySelector('[data-rpos-new-total]');
            if (input) { setTimeout(function () { newTotal(input); }, 0); }
        }
    });
})();
