/*
 * Help / FAQ (#170, modules/help/views/page.php): the search box hides the questions without every typed word (in the
 * question or its answer, accents and case ignored) and the groups left empty, and says so when none is left; a
 * question named in the address (help#q-<id>) opens and is scrolled to, the search cleared if it hid it. Old browsers (Chromium 99) too.
 */
(function () {
    'use strict';
    var fold = function (text: string) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    };

    var start = function () {
        var root = document.querySelector('[data-rpos-help]');
        if (!root) { target = null; return; }
        var find = root.querySelector<HTMLInputElement>('[data-rpos-help-find]');
        var nothing = root.querySelector<HTMLElement>('[data-rpos-help-nothing]');
        var questions: HTMLDetailsElement[] = Array.prototype.slice.call(root.querySelectorAll('[data-rpos-help-q]'));
        var groups: HTMLElement[] = Array.prototype.slice.call(root.querySelectorAll('[data-rpos-help-group]'));
        var texts = questions.map(function (q) { return fold(q.textContent); });

        var filter = function () {
            var words = fold(find!.value).split(/\s+/).filter(function (w) { return w !== ''; });
            var shown = 0;
            questions.forEach(function (q, i) {
                var hit = words.every(function (w) { return texts[i].indexOf(w) !== -1; });
                q.hidden = !hit;
                if (hit) { shown++; }
            });
            groups.forEach(function (g) {
                g.hidden = g.querySelector('[data-rpos-help-q]:not([hidden])') === null;
            });
            if (nothing) { nothing.hidden = shown > 0; }
        };

        // a question named in the address: shown (the search cleared if it hid it), opened, scrolled to
        var open_target = function () {
            var id = decodeURIComponent((location.hash || '').slice(1));
            if (id.indexOf('q-') !== 0) { return; }
            var q = document.getElementById(id) as HTMLDetailsElement | null;
            if (!q || !q.matches('[data-rpos-help-q]')) { return; }
            if (q.hidden && find) {
                find.value = '';
                filter();
            }
            q.open = true;
            var marked = root!.querySelectorAll('[data-rpos-help-q].is-target');
            for (var i = 0; i < marked.length; i++) { marked[i].classList.remove('is-target'); }
            q.classList.add('is-target');
            q.scrollIntoView({ block: 'start' });
        };

        if (find) {
            // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
            var timer: number | null = null;
            find.addEventListener('input', function () {
                clearTimeout(timer!);
                timer = setTimeout(filter, 150);
            });
            find.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && find!.value !== '') {
                    find!.value = '';
                    filter();
                }
            });
        }
        open_target();
        target = open_target;
    };
    // one listener for the address's question, the shown page's (#222: a page swapped in brings its own)
    var target: (() => void) | null = null;
    window.addEventListener('hashchange', function () { if (target) { target(); } });

    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(start);
}());
