/*
 * Investigation as steps (#185; owner, 2026-10-31: "again long form sabe ko dapat na next next ito";
 * modules/investigation/views/page.php): one section at a time, Back / Next, and the rail of every section to jump to.
 * - The step is the address's #rpos-rca-<section> (kept with replaceState, so a refresh or a shared link opens it, and
 *   the old #rpos-rca-... links still open their section); none or an unknown one: the first, the story.
 * - A section is asked for when it is shown (htmx: hx-trigger "rpos-rca-show once"), the next one with it, so Next is
 *   ready; the story and the scorecard come with the page as before.
 * - The rail marks the step one is on (aria-current), the ones seen, and the ones that found something (amber).
 * - Without this script every section stands one under another, as before.
 * Chrome 99: ES5, no :has.
 */
(function () {
    'use strict';
    // one listener each for the address and htmx's swaps, the shown page's (#222: a page swapped in brings its own)
    var onHash: (() => void) | null = null;
    var onSwap: ((event: CustomEvent<RposHtmxDetail>) => void) | null = null;
    window.addEventListener('hashchange', function () { if (onHash) { onHash(); } });
    document.addEventListener('htmx:afterSwap', function (event) { if (onSwap) { onSwap(event); } });

    var start = function () {
        onHash = onSwap = null;
        var root = document.querySelector('[data-rpos-rca-steps]');
        if (!root) { return; }
        var steps: HTMLElement[] = Array.prototype.slice.call(root.querySelectorAll('[data-rpos-rca-step]'));
        if (steps.length === 0) { return; }
        var links: { [id: string]: HTMLAnchorElement | undefined } = {};
        Array.prototype.forEach.call(root.querySelectorAll('[data-rpos-rca-nav]'), function (a: HTMLAnchorElement) { links['rpos-rca-' + a.getAttribute('data-rpos-rca-nav')] = a; });
        var rail = root.querySelector<HTMLOListElement>('[data-rpos-rca-rail] ol');
        var of = root.getAttribute('data-rpos-rca-of') || '%1 / %2';
        var current = -1;
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        var find = function (hash: string | null) {
            var id = String(hash || '').replace(/^#/, '');
            for (var i = 0; i < steps.length; i++) {
                if (steps[i].id === id) { return i; }
            }
            return -1;
        };
        var title = function (i: number) {
            var a = steps[i] ? links[steps[i].id] : null;
            var name = a ? a.querySelector('.rpos-rca-nav-name') : null;
            return name ? name.textContent : '';
        };
        var ask = function (i: number) {
            if (i >= 0 && i < steps.length && window.htmx) { window.htmx.trigger(steps[i], 'rpos-rca-show'); }
        };
        // a section that found something: its chip in amber (the check's count says so, #147)
        var mark = function (step: Element) {
            var a = links[step.id];
            if (a && step.querySelector('.rpos-rca-count.has-findings, .rpos-rca-sinag')) { a.classList.add('has-findings'); }
        };
        // the rail keeps the step in sight: on a narrow screen it slides sideways, never the page
        var reveal = function (a: HTMLAnchorElement | undefined) {
            if (!rail || !a) { return; }
            var item = a.parentNode as HTMLElement;
            if (rail.scrollWidth > rail.clientWidth + 2) {
                rail.scrollLeft = Math.max(0, item.offsetLeft - (rail.clientWidth - item.offsetWidth) / 2);
            } else if (rail.scrollHeight > rail.clientHeight + 2) {
                rail.scrollTop = Math.max(0, item.offsetTop - (rail.clientHeight - item.offsetHeight) / 2);
            }
        };
        var show = function (i: number, moved: boolean) {
            i = Math.max(0, Math.min(steps.length - 1, i));
            current = i;
            root!.classList.add('is-stepped');
            steps.forEach(function (step, k) {
                step.classList.toggle('is-current', k === i);
                var a = links[step.id];
                if (!a) { return; }
                if (k === i) {
                    a.setAttribute('aria-current', 'step');
                    a.classList.add('is-seen');
                } else {
                    a.removeAttribute('aria-current');
                }
            });
            var count = of.replace('%1', String(i + 1)).replace('%2', String(steps.length));
            Array.prototype.forEach.call(root!.querySelectorAll('[data-rpos-rca-count]'), function (el: Element) { el.textContent = count; });
            Array.prototype.forEach.call(root!.querySelectorAll('[data-rpos-rca-pager]'), function (bar: HTMLElement) { bar.hidden = false; });
            Array.prototype.forEach.call(root!.querySelectorAll('[data-rpos-rca-go]'), function (b: HTMLButtonElement) {
                var to = i + parseInt(b.getAttribute('data-rpos-rca-go')!, 10);
                b.disabled = to < 0 || to >= steps.length;
            });
            Array.prototype.forEach.call(root!.querySelectorAll('[data-rpos-rca-name]'), function (el: Element) {
                var to = i + parseInt(el.getAttribute('data-rpos-rca-name')!, 10);
                el.textContent = to >= 0 && to < steps.length ? title(to) : '';
            });
            // after htmx has taken the page's sections over (its own DOMContentLoaded runs first, but not always)
            setTimeout(function () { ask(i); ask(i + 1); }, 0);
            reveal(links[steps[i].id]);
            if (window.history && history.replaceState) {
                history.replaceState(history.state, '', location.pathname + location.search + '#' + steps[i].id);
            }
            if (moved) {
                // the new section from its top, under the sticky header; the focus on it for a screen reader
                var stage = root!.querySelector('.rpos-rca-stage') || root!;
                var sticky = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--radiance-sticky-h'), 10) || 0;
                var top = stage.getBoundingClientRect().top + window.pageYOffset - sticky - 12;
                if (window.pageYOffset > top) { window.scrollTo({ top: top, behavior: reduce ? 'auto' : 'smooth' }); }
                try { steps[i].focus({ preventScroll: true }); } catch (e) { steps[i].focus(); }
            }
        };

        root.addEventListener('click', function (event) {
            var t = event.target as Element | null;
            if (!t || !t.closest) { return; }
            var go = t.closest<HTMLButtonElement>('[data-rpos-rca-go]');
            if (go && !go.disabled) {
                event.preventDefault();
                show(current + parseInt(go.getAttribute('data-rpos-rca-go')!, 10), true);
                return;
            }
            var a = t.closest('[data-rpos-rca-nav]');
            if (a) {
                var i = find(a.getAttribute('href'));
                if (i >= 0) {
                    event.preventDefault();
                    show(i, true);
                }
            }
        });
        // a link to a section, or the address's # changed by hand
        onHash = function () {
            var i = find(location.hash);
            if (i >= 0 && i !== current) { show(i, true); }
        };
        onSwap = function (event: CustomEvent<RposHtmxDetail>) {
            var target = event.detail && event.detail.target;
            if (target && target.hasAttribute && target.hasAttribute('data-rpos-rca-step')) { mark(target); }
        };
        steps.forEach(mark);
        var first = find(location.hash);
        show(first < 0 ? 0 : first, false);
    };
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(start);
}());
