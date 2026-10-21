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
