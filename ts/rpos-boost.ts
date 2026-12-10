/*
 * Moving between POS v3's pages without reloading the whole page (#222; owner, 2026-11-07: "hindi pa SPA"; dialog: every
 * page, the register too). A click on a link to another page of the shop fetches that page (a normal GET, with
 * X-Rpos-Boost: 1) and swaps only its page area, #rpos-page: the header and its menu, the footer and its Sinag, the
 * slide-over and the toasts stay, so nothing flashes. Sinag's small loader shows after 200 ms (modules/templates).
 *
 * Safe by default: whatever is not the shop's normal page comes as a full page load, as before:
 *   - a link with a target, a download, an htmx request of its own, inside the slide-over, or marked
 *     data-rpos-boost="off"; another site; a file, receipt, slip, print, export or sign-out address;
 *   - an answer that is not this shop's normal page (the sign-in page after a session ends, a receipt's own layout,
 *     an error page), from another release, or for another session (its csrf-token differs);
 *   - a page whose own scripts have not been made ready for it (READY below), or a network error.
 * The page's scripts: each script file is loaded once; rposPage(start) (defined here, before any other script) runs a
 * page's start now and again for every page swapped in later, so a script binds its page once per page and its
 * document listeners once in all. A page's inline scripts run each time; its stylesheets load before the swap (a late or failed one: a whole page load).
 * Back and Forward swap pages the same way, htmx's pushed entries too (the slide-over's own entries are its own,
 * rpos-dialog.js). Where the
 * browser has it and less motion is not asked for, the swap is a View Transition (Chrome 111+; the cashier PCs' Chrome
 * 99/109 swap at once, and nothing depends on it).
 */
(function () {
    'use strict';
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)');

    // ---------------------------------------------------------------- rposPage: a page's start, now and for every page after
    var hooks: RposPageStart[] = [];
    var generation = 0;
    var run = function (fn: RposPageStart, root: Document | HTMLElement) {
        try { fn(root); } catch (e) { if (window.console) { console.error(e); } }
    };
    window.rposPage = function (fn) {
        if (typeof fn !== 'function') { return; }
        fn.rposGeneration = generation;
        hooks.push(fn);
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () { run(fn, document); }, { once: true });
        } else {
            run(fn, document);
        }
    };

    // a page's own scripts that are ready for a swap: started through rposPage, or only listening on the document (and
    // htmx:load, which a swap triggers on the page), or a library loaded once. A page with any other script of its own
    // comes as a full page load. A new page script joins this list once it is one of those.
    var READY: Record<string, boolean> = {};
    [
        'rpos-float.js', 'rpos-people.js', 'rpos-scan.js', 'rpos-sales.js', 'rpos-tiles.js', 'rpos-picker.js',
        'rpos-catalogue.js', 'rpos-config.js', 'rpos-drafts.js', 'rpos-help.js', 'rpos-investigation.js', 'rpos-orders.js',
        'rpos-receivings.js', 'rpos-refer.js', 'rpos-reports.js', 'rpos-tutorials.js', 'rpos-office.js', 'rpos-spot.js', 'rpos-mesa.js',
        'rpos-qr.js', 'rpos-activity.js', 'rpos-barcodes.js', 'rpos-coverage.js', 'rpos-sales-manage.js',
        'rpos-system-info.js', 'rpos-training.js', 'rpos-papers-ocr.js', 'rpos-scan-photos.js',
        'rpos-escpos.js', 'rpos-printer.js', 'rpos-printer-settings.js',
        'lib/qrcode.js', 'lib/leaflet/leaflet.js', 'lib/ocr/rpos-ocr.min.js'
    ].forEach(function (n) { READY[n] = true; });

    var meta = function (doc: Document, name: string) { var m = doc.querySelector('meta[name="' + name + '"]'); return m ? m.getAttribute('content') || '' : ''; };
    var release = function (doc: Document) { try { return (JSON.parse(meta(doc, 'rpos-update') || '{}') as { release?: string }).release || ''; } catch (e) { return ''; } };
    var base = function () { return meta(document, 'rpos-base'); };
    var fileName = function (src: string | null) { return String(src).split('?')[0].split('#')[0].replace(/^.*\/js\//, ''); };
    var addressOf = function (url: string) {
        // the page's own address, without the slide-over's ?rpos_open (rpos-dialog.js) or a #
        var u = new URL(url, location.href);
        u.searchParams.delete('rpos_open');
        return u.pathname + (u.searchParams.toString() ? '?' + u.searchParams.toString() : '');
    };
    var shown = addressOf(location.href);
    var NOT_PAGES = /(^|\/)(logout|login|sso|clock|receipt|receipts|slip|print|export|exports|csv|pdf|download|file|page_file|certificate|void_slip|ewallet_slip)(\/|$|\?)|\.(pdf|csv|xlsx?|zip|png|jpe?g|webp|gif|mp4|txt|json)(\?|$)/i;

    var boostable = function (a: HTMLAnchorElement | null, event: MouseEvent): a is HTMLAnchorElement {
        if (!a || !a.href || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return false; }
        if ((a.target && a.target !== '_self') || a.hasAttribute('download')) { return false; }
        if (a.closest('[data-rpos-boost="off"], #rpos-dialog, .radiance-to-top')) { return false; }
        // htmx's own requests and the slide-over's links are htmx's
        if (a.matches('[hx-get], [hx-post], [hx-put], [hx-delete], [data-hx-get], [data-rpos-dialog], .modal-dlg')) { return false; }
        if (!base() || a.origin !== location.origin) { return false; }
        var path = a.pathname + a.search;
        var start = new URL(base(), location.href).pathname;
        if (path.indexOf(start) !== 0 || NOT_PAGES.test(path.slice(start.length))) { return false; }
        // a # on this same page is the browser's: a link that is only "#" too (its .hash is empty, so it is told by the
        // href itself: the report's + opened a sale's lines and the page was fetched again over them, closing them)
        if ((a.hash || /^#/.test(a.getAttribute('href') || '')) && addressOf(a.href) === shown) { return false; }
        return true;
    };

    // ---------------------------------------------------------------- Sinag's small loader, after 200 ms (modules/templates)
    var waiting = 0;
    var loaderTimer: number | null = null;
    var loading = function (on: boolean) {
        waiting = Math.max(0, waiting + (on ? 1 : -1));
        if (waiting > 0 && !loaderTimer && !document.documentElement.classList.contains('rpos-is-loading')) {
            loaderTimer = setTimeout(function () {
                loaderTimer = null;
                if (waiting > 0) { document.documentElement.classList.add('rpos-is-loading'); }
            }, 200);
        }
        if (waiting === 0) {
            if (loaderTimer) { clearTimeout(loaderTimer); loaderTimer = null; }
            document.documentElement.classList.remove('rpos-is-loading');
        }
    };
    window.rposLoading = loading;
    // a panel or the slide-over that takes a while (never a poll), the same loader; counted on the request itself, so
    // one whose element a page swap took away still ends, and only once htmx really sends it (htmx:beforeSend): one
    // another listener cancels (rpos-update.js while Sinag's update cover is up) never ends, and kept the loader on (#238)
    var watched = function (elt: Element | null) { return elt && !(elt.getAttribute && /every /.test(elt.getAttribute('hx-trigger') || '')); };
    document.addEventListener('htmx:beforeSend', function (e) {
        var xhr: (XMLHttpRequest & { rposWaiting?: boolean }) | null = e.detail && e.detail.xhr;
        if (!xhr || xhr.rposWaiting || !watched(e.target as Element | null)) { return; }
        xhr.rposWaiting = true;
        loading(true);
        xhr.addEventListener('loadend', function () { loading(false); }, { once: true });
    });

    // ---------------------------------------------------------------- one page swapped in
    // the script files already on the page, each loaded once. This file is first in the head, so the page's own scripts
    // come after it: they are marked once the page is parsed, and again just before every swap (#242: a page loaded
    // whole, left by a swap and opened again by one ran rpos-scan.js, rpos-sales.js and rpos-tiles.js a second time,
    // their listeners twice, so one tile tap or scan added the item twice)
    var loadedScripts: Record<string, boolean> = {};
    var markLoaded = function () {
        Array.prototype.forEach.call(document.scripts, function (s: HTMLScriptElement) { if (s.src) { loadedScripts[fileName(s.src)] = true; } });
    };
    markLoaded();
    document.addEventListener('DOMContentLoaded', markLoaded);

    // A page's own stylesheets (#431). A whole page prints them inside #rpos-page, so a swap that "already has" one of them
    // there and then drops the old page takes it away with it (Home's offer links rpos-tutorials.css; Tutorials, opened
    // from Home, came unstyled). Here every stylesheet a swapped page needs is a link of ours in the head, marked
    // data-rpos-page-css, and the swap waits for each one (a failed or slow one is a whole page load, never an unstyled
    // page). The links of the page left that the next page does not name go with the swap, and the order is the page's,
    // so a swapped page is styled as a whole page load of it.
    var PAGE_CSS = 'data-rpos-page-css';
    var CSS_WAIT_MS = 10000;
    var loads = typeof WeakMap === 'function' ? new WeakMap<HTMLLinkElement, Promise<unknown>>() : null;
    var ours = function () { return Array.prototype.slice.call(document.head.querySelectorAll('link[' + PAGE_CSS + ']')) as HTMLLinkElement[]; };
    var styles = function (next: HTMLElement): Promise<string[]> {
        var layout: Record<string, boolean> = {};
        Array.prototype.forEach.call(document.head.querySelectorAll('link[rel="stylesheet"]:not([' + PAGE_CSS + '])'), function (l: HTMLLinkElement) { layout[l.href] = true; });
        var mine = ours();
        var want: string[] = [];
        Array.prototype.forEach.call(next.querySelectorAll('link[rel="stylesheet"]'), function (l: HTMLLinkElement) {
            var href = new URL(l.getAttribute('href')!, location.href).href;
            if (!layout[href] && want.indexOf(href) < 0) { want.push(href); }
        });
        var waits: Promise<unknown>[] = [];
        var after = false; // once one link is new, the ones after it are made again, so the cascade is in the page's order
        var last = -1;
        want.forEach(function (href) {
            var at = -1;
            mine.forEach(function (l, i) { if (l.href === href) { at = i; } });
            var link = at >= 0 ? mine[at] : null;
            if (link && (after || at < last)) { link.parentNode!.removeChild(link); link = null; }
            if (link) {
                last = at;
                var pending = loads && loads.get(link);
                if (pending) { waits.push(pending); }
                return;
            }
            after = true;
            var made = document.createElement('link');
            made.rel = 'stylesheet';
            made.href = href;
            made.setAttribute(PAGE_CSS, '');
            var loaded = new Promise(function (done, fail) {
                var timer = setTimeout(function () { fail(new Error('a stylesheet is late')); }, CSS_WAIT_MS);
                made.onload = function () { clearTimeout(timer); done(null); };
                made.onerror = function () { clearTimeout(timer); fail(new Error('a stylesheet failed')); };
            });
            // a link that failed is taken out, so the next swap asks for it again and never counts it as there
            loaded.then(null, function () { if (made.parentNode) { made.parentNode.removeChild(made); } });
            if (loads) { loads.set(made, loaded); }
            waits.push(loaded);
            document.head.appendChild(made);
        });
        return Promise.all(waits).then(function () { return want; });
    };
    // the swap itself: the page left takes its stylesheets with it
    var dropStyles = function (keep: string[]) {
        ours().forEach(function (l) { if (keep.indexOf(l.href) < 0) { l.parentNode!.removeChild(l); } });
    };

    // the page's scripts, in order: a file once (a file already here is skipped), an inline script each time, in place
    var scripts = function (fresh: HTMLElement) {
        var list: HTMLScriptElement[] = Array.prototype.slice.call(fresh.querySelectorAll('script'));
        return list.reduce(function (chain: Promise<unknown>, old) {
            return chain.then(function () {
                if (!old.parentNode) { return null; }
                if (old.src) {
                    var name = fileName(old.src);
                    if (loadedScripts[name]) { old.parentNode.removeChild(old); return null; }
                    loadedScripts[name] = true;
                }
                var s = document.createElement('script');
                Array.prototype.forEach.call(old.attributes, function (at: Attr) { s.setAttribute(at.name, at.value); });
                if (!old.src) { s.textContent = old.textContent; old.parentNode.replaceChild(s, old); return null; }
                s.async = false;
                return new Promise(function (done) {
                    s.onload = s.onerror = done;
                    old.parentNode!.replaceChild(s, old);
                });
            });
        }, Promise.resolve() as Promise<unknown>);
    };

    var syncShell = function (doc: Document) {
        document.title = doc.title;
        // the menu's current page
        var theirs = doc.querySelectorAll('#navbar-collapse a[href]');
        Array.prototype.forEach.call(document.querySelectorAll('#navbar-collapse a[href]'), function (a: Element, i: number) {
            var other = theirs[i];
            if (!other) { return; }
            a.className = other.className;
            if (other.getAttribute('aria-current')) { a.setAttribute('aria-current', other.getAttribute('aria-current')!); } else { a.removeAttribute('aria-current'); }
        });
        // a phone's open menu closes
        var menu = document.getElementById('navbar-collapse');
        if (menu && menu.classList.contains('in')) {
            menu.classList.remove('in');
            var toggle = document.querySelector('[data-target="#navbar-collapse"], [aria-controls="navbar-collapse"]');
            if (toggle) { toggle.setAttribute('aria-expanded', 'false'); toggle.classList.add('collapsed'); }
        }
        // the top bar's counts as the page drew them (the live stream keeps them after)
        Array.prototype.forEach.call(doc.querySelectorAll('[data-rpos-badge]'), function (el: HTMLElement) {
            var mine = document.querySelector<HTMLElement>('[data-rpos-badge="' + el.getAttribute('data-rpos-badge') + '"]');
            if (mine) { mine.textContent = el.textContent; mine.hidden = el.hidden; }
        });
    };

    var seq = 0;
    var aborter: AbortController | null = null;
    var full = function (url: string) { location.assign(url); };

    var navigate = function (url: string, push: boolean, y: number) {
        var mine = ++seq;
        if (aborter) { try { aborter.abort(); } catch (e) {} }
        aborter = 'AbortController' in window ? new AbortController() : null;
        loading(true);
        var settle = function () { if (mine === seq) { loading(false); } };
        var target = url;
        return fetch(url, { credentials: 'same-origin', headers: { 'X-Rpos-Boost': '1', Accept: 'text/html' }, signal: aborter ? aborter.signal : undefined })
            .then(function (r) {
                if ((r.headers.get('content-type') || '').indexOf('text/html') < 0) { throw new Error('not a page'); }
                if (r.redirected) { target = r.url; }
                return r.text();
            })
            .then(function (html) {
                if (mine !== seq) { return null; }
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var next = doc.getElementById('rpos-page');
                if (!next || meta(doc, 'csrf-token') !== meta(document, 'csrf-token') || release(doc) !== release(document)) { throw new Error('not this shell'); }
                var unready = Array.prototype.some.call(next.querySelectorAll('script[src]'), function (s: Element) { return !READY[fileName(s.getAttribute('src'))]; });
                if (unready) { throw new Error('a page script not ready'); }
                return styles(next).then(function (keep) {
                    if (mine !== seq) { return null; }
                    return swap(doc, next!, target, push, y, keep);
                });
            })
            .then(settle, function (e: Error) {
                settle();
                if (e && e.name === 'AbortError') { return; }
                if (mine === seq) { full(target); }
            });
    };

    var swap = function (doc: Document, next: HTMLElement, url: string, push: boolean, y: number, keep: string[]) {
        var current = document.getElementById('rpos-page');
        if (!current) { full(url); return null; }
        markLoaded();
        // one slide-over and one toast region, outside the page (Table::dialog() prints them once a request)
        ['rpos-dialog', 'rpos-toasts'].forEach(function (id) {
            var mine = document.getElementById(id);
            if (mine && current!.contains(mine)) { document.body.appendChild(mine); }
            var theirs = next.querySelector('#' + id);
            if (theirs) { theirs.parentNode!.removeChild(theirs); }
        });
        // its stylesheets are in the head (styles above)
        Array.prototype.forEach.call(next.querySelectorAll('link[rel="stylesheet"]'), function (l: Element) { l.parentNode!.removeChild(l); });
        var fresh = document.importNode(next, true);
        var apply = function () {
            dropStyles(keep);
            current!.parentNode!.replaceChild(fresh, current!);
            syncShell(doc);
            shown = addressOf(url);
            if (push) {
                saveScroll();
                history.pushState({ rposPage: true, y: 0 }, '', url);
            }
            var hash = new URL(url, location.href).hash;
            var anchor = hash && document.getElementById(decodeURIComponent(hash.slice(1)));
            if (anchor) { anchor.scrollIntoView(); } else { window.scrollTo(0, y || 0); }
        };
        var transition: ViewTransition | null = null;
        // not while the theme switch's own transition runs (rpos.js, #221: data-rpos-switching on #rpos)
        if (document.startViewTransition && !(reduce && reduce.matches) && !document.documentElement.hasAttribute('data-rpos-switching')) {
            transition = document.startViewTransition(apply);
            // a swap that a newer one skips ends its animation with "Transition was skipped": not an error (the page is swapped)
            transition.ready.catch(function () {});
        } else {
            apply();
        }
        var applied = transition ? transition.updateCallbackDone : Promise.resolve();
        return applied.then(function () {
            generation++;
            if (window.htmx) { htmx.process(fresh); }
            return scripts(fresh);
        }).then(function () {
            hooks.forEach(function (fn) { if (fn.rposGeneration! < generation) { run(fn, fresh); } });
            if (window.htmx) { htmx.trigger(fresh, 'htmx:load'); }
            document.dispatchEvent(new CustomEvent('rpos:page', { detail: { root: fresh, url: url } }));
            // the page's own title or first field, for a screen reader and the keyboard
            var focus = fresh.querySelector('[data-rpos-focus]') ? null : (fresh.querySelector<HTMLElement>('[autofocus]') || fresh.querySelector('h1'));
            if (focus) {
                if (!focus.hasAttribute('tabindex') && focus.tagName === 'H1') { focus.setAttribute('tabindex', '-1'); }
                try { focus.focus({ preventScroll: true }); } catch (e) {}
            }
        });
    };

    var saveScroll = function () {
        try { history.replaceState(Object.assign({}, history.state || {}, { rposPage: true, y: window.scrollY }), ''); } catch (e) {}
    };

    // (feature tests: a browser without them gets whole pages)
    if (window.history && (window as Partial<Window>).fetch && window.DOMParser && 'replaceState' in history) {
        try { history.replaceState(Object.assign({}, history.state || {}, { rposPage: true }), ''); } catch (e) {}
        document.addEventListener('click', function (event) {
            var a = (event.target as Element).closest ? (event.target as Element).closest<HTMLAnchorElement>('a[href]') : null;
            if (!document.getElementById('rpos-page') || !boostable(a, event)) { return; }
            event.preventDefault();
            navigate(a.href, true, 0);
        });
        // Back and Forward: another page is swapped in the same way. Registered before htmx's own listener (this file loads
        // first), so an htmx entry (Settings' tabs, hx-push-url) comes back as its page here too, not as htmx's snapshot of
        // the whole body. The slide-over's own entries (rpos-dialog.js) stay on this page and go on to its listener.
        window.addEventListener('popstate', function (event) {
            var state: { rposPage?: boolean; htmx?: boolean; y?: number } = event.state || {};
            if (addressOf(location.href) === shown || (!state.rposPage && !state.htmx)) { return; }
            event.stopImmediatePropagation();
            navigate(location.href, false, state.y || 0);
        });
        document.addEventListener('htmx:pushedIntoHistory', function () { shown = addressOf(location.href); });
        window.addEventListener('pagehide', saveScroll);
    }
})();
