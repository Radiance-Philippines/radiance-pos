/*
 * The Sales register's Tiles view (#188; owner, 2026-10-31: "Item tiles to tap"). views/sales/tiles_panel.php draws the
 * panel once (hx-preserve keeps it while the register redraws); this fills it from sales/tiles (views/sales/tiles.php):
 *   - a tab (Best sellers, All items, a category, Kits) loads its tiles; Show more adds the next page under them;
 *   - typing in "Find or scan" narrows the tiles, 300 ms after the last key (a scan's Enter adds the item as always:
 *     its text never becomes a search);
 *   - a tap sends the tile's value through the scan queue (rpos-scan.js: rpos:add-item), so it is added exactly as a
 *     picked suggestion is; each tile says how many of it the sale holds;
 *   - the register's branch changed: the tiles load again for it (their stock is the branch's);
 *   - a skeleton while a load takes a moment; an error, offline or signed out says so, with the way out.
 * Only listens on document, so it keeps working across the register's redraws.
 */
(function () {
    'use strict';

    /** A load that failed, kept in the body's data-rpos-failed for Try again */
    interface FailedLoad {
        tab: string;
        q: string;
        page: number;
    }
    /** What a load fails with: fetch's own error (its AbortError too), or the state the answer's check throws */
    interface LoadFailure {
        name?: string;
        state?: string;
    }
    /** The rpos-table-refresh event's detail (the server's HX-Trigger: a form of the slide-over was saved) */
    interface TableRefreshDetail {
        table?: string;
        highlight?: string;
    }
    /** The rpos-register-view event's detail (home/register_view's HX-Trigger: the view chosen in Profile) */
    interface RegisterViewDetail {
        view: string;
    }

    var DEBOUNCE = 300;
    var SKELETON_AFTER = 200;
    var panel = function () { return document.getElementById('rpos-tiles'); };
    var box = function () { return document.querySelector<HTMLInputElement>('#rpos-register #item[data-rpos-tiles-search]'); };
    // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
    var timer: number | null = null;
    var pending: AbortController | null = null;
    var lastTab: string | null = null;

    // what the box holds as typed (its hint, written into it by rpos-sales.js when it loses the focus, is nothing)
    var typed = function () {
        var b = box();
        if (!b) { return ''; }
        var value = b.value.trim();
        return value === b.getAttribute('data-rpos-hint') ? '' : value;
    };

    var body = function () { var p = panel(); return p ? p.querySelector('.rpos-tiles-body') : null; };
    var shown = function () {
        var b = body();
        return { tab: b ? b.getAttribute('data-rpos-tab') || '' : '', q: b ? b.getAttribute('data-rpos-q') || '' : '' };
    };

    var template = function (state: string) {
        var p = panel();
        var t = p ? p.querySelector('template[data-rpos-tiles-state="' + state + '"]') : null;
        return t ? t.innerHTML : '';
    };

    // ---------------------------------------------------------------- loading

    var load = function (tab: string | null, q: string, page: number) {
        var p = panel();
        if (!p) { return; }
        page = page || 1;
        if (pending) { pending.abort(); }
        var controller = window.AbortController ? new AbortController() : null;
        pending = controller;
        var url = p.getAttribute('data-rpos-tiles-url') + '?tab=' + encodeURIComponent(tab || '') + '&q=' + encodeURIComponent(q || '') + '&page=' + page;
        var more = page > 1 ? p.querySelector<HTMLButtonElement>('[data-rpos-tiles-more]') : null;
        var skeleton: number | null = null; // none for Show more: clearTimeout(null) does nothing
        if (more) {
            more.disabled = true;
            more.classList.add('htmx-request');
        } else {
            p.classList.add('is-loading');
            p.setAttribute('aria-busy', 'true');
            // a skeleton only for a slow load (rpos-motion.css): a fast one never flashes it
            skeleton = setTimeout(function () {
                var b = body();
                if (b && pending === controller) {
                    b.innerHTML = template('loading');
                    clearFoot();
                }
            }, SKELETON_AFTER);
        }
        var done = function () {
            clearTimeout(skeleton!);
            if (pending === controller) { pending = null; }
            p!.classList.remove('is-loading');
            p!.setAttribute('aria-busy', 'false');
        };
        fetch(url, { credentials: 'same-origin', headers: { 'HX-Request': 'true', 'Accept': 'text/html' }, signal: controller ? controller.signal : undefined })
            .then(function (response) {
                if (response.status === 401) { throw { state: 'session' }; }
                if (!response.ok) { throw { state: navigator.onLine === false ? 'offline' : 'error' }; }
                return response.text();
            })
            .then(function (html) {
                if (controller && controller.signal.aborted) { return; }
                done();
                p!.setAttribute('data-rpos-loaded', '1');
                if (page > 1) {
                    var tmp = document.createElement('template');
                    tmp.innerHTML = html;
                    var grid = p!.querySelector('.rpos-tiles');
                    var tiles = tmp.content.querySelector('[data-rpos-tiles-page]');
                    var foot = tmp.content.querySelector('.rpos-tiles-foot');
                    if (grid && tiles) {
                        var first = tiles.firstElementChild as HTMLElement | null;
                        while (tiles.firstChild) { grid.appendChild(tiles.firstChild); }
                        if (first) { first.focus({ preventScroll: true }); }
                    }
                    var oldFoot = p!.querySelector('.rpos-tiles-foot');
                    if (oldFoot && foot) { oldFoot.replaceWith(foot); }
                } else {
                    p!.querySelector('.rpos-tiles-content')!.innerHTML = html;
                    var now = shown();
                    if (!now.q) { lastTab = now.tab; }
                    showActive();
                }
                counts();
                fit();
            })
            .catch(function (error: LoadFailure) {
                if (error && error.name === 'AbortError') { return; }
                done();
                if (more) {
                    more.disabled = false;
                    more.classList.remove('htmx-request');
                }
                var state = error && error.state ? error.state : (navigator.onLine === false ? 'offline' : 'error');
                var b = body();
                if (!b) {
                    p!.querySelector('.rpos-tiles-content')!.innerHTML = '<div class="rpos-tiles-body"></div>';
                    b = body();
                }
                b!.setAttribute('data-rpos-failed', JSON.stringify({ tab: tab || '', q: q || '', page: page }));
                if (page > 1) {
                    var notice = document.createElement('div');
                    notice.innerHTML = template(state);
                    var foot = p!.querySelector('.rpos-tiles-foot');
                    if (foot) { foot.replaceChildren.apply(foot, Array.prototype.slice.call(notice.childNodes)); }
                } else {
                    // never loaded: the skeleton's tabs go too; else the tab's own line and its Show more
                    var head = p!.querySelector('.rpos-tiles-head');
                    if (head && !p!.hasAttribute('data-rpos-loaded')) { head.innerHTML = ''; }
                    var note = p!.querySelector('.rpos-tiles-note');
                    if (note) { note.remove(); }
                    clearFoot();
                    b!.innerHTML = template(state);
                }
                fit();
            });
    };

    var clearFoot = function () {
        var foot = panel() ? panel()!.querySelector('.rpos-tiles-foot') : null;
        if (foot) { foot.replaceChildren(); }
    };

    var retry = function () {
        var b = body();
        var failed: FailedLoad | null = null;
        try { failed = b ? JSON.parse(b.getAttribute('data-rpos-failed') || 'null') as FailedLoad | null : null; } catch (e) { failed = null; }
        if (failed) {
            b!.removeAttribute('data-rpos-failed');
            load(failed.tab, failed.q, failed.page);
        } else {
            var now = shown();
            load(now.tab || lastTab || '', typed(), 1);
        }
    };

    // ---------------------------------------------------------------- the tabs: which side has more

    var edges = function () {
        var p = panel();
        var track = p ? p.querySelector('.rpos-tiles-tabs:not(.rpos-tiles-tabs-ghost)') : null;
        if (!track) { return; }
        var max = track.scrollWidth - track.clientWidth;
        track.classList.toggle('has-more-start', max > 1 && track.scrollLeft > 1);
        track.classList.toggle('has-more-end', max > 1 && track.scrollLeft < max - 1);
    };
    var showActive = function () {
        var p = panel();
        var active = p ? p.querySelector('.rpos-tiles-tab.is-active') : null;
        var track = active ? active.parentNode as Element | null : null;
        if (track) {
            var t = track.getBoundingClientRect();
            var a = active!.getBoundingClientRect();
            if (a.left < t.left || a.right > t.right) { track.scrollLeft += a.left - t.left - 8; }
        }
        edges();
    };
    document.addEventListener('scroll', function (event) {
        if (event.target && (event.target as Element).classList && (event.target as Element).classList.contains('rpos-tiles-tabs')) { edges(); }
    }, true);
    window.addEventListener('resize', function () { edges(); });
    // a mouse wheel over the tabs slides them sideways
    document.addEventListener('wheel', function (event) {
        var track = event.target && (event.target as Element).closest ? (event.target as Element).closest('.rpos-tiles-tabs') : null;
        if (!track || track.scrollWidth <= track.clientWidth || Math.abs(event.deltaY) <= Math.abs(event.deltaX)) { return; }
        event.preventDefault();
        track.scrollLeft += event.deltaY;
    }, { passive: false });

    // ---------------------------------------------------------------- how many of each item the sale holds

    var counts = function () {
        var p = panel();
        if (!p) { return; }
        var held: Record<string, number> = {};
        document.querySelectorAll('#rpos-register tbody.cart-line-group[data-item-id]').forEach(function (line) {
            var id = line.getAttribute('data-item-id');
            var qty = parseFloat(line.getAttribute('data-qty') || '0');
            if (!isNaN(qty)) { held[id!] = (held[id!] || 0) + qty; }
        });
        p.querySelectorAll('.rpos-tile[data-item-id]').forEach(function (tile) {
            var badge = tile.querySelector<HTMLElement>('.rpos-tile-count');
            if (!badge) { return; }
            var qty = held[tile.getAttribute('data-item-id')!] || 0;
            if (qty) {
                badge.textContent = (Math.round(qty * 1000) / 1000).toString().replace('-', '−');
                badge.hidden = false;
                tile.classList.add('is-held');
            } else {
                badge.hidden = true;
                tile.classList.remove('is-held');
            }
        });
    };

    // ---------------------------------------------------------------- the tiles' own scroll area (#233)
    // owner, 2026-11-07, on his tablet: "hindi scrollable yung tiles"; dialog "Oo, sariling scroll ang tiles". Where the
    // sale sits beside the tiles (a tablet, a PC), only the tiles scroll, in a box as tall as the screen allows under the
    // search and the tabs, so the search box and the sale stay in view; Show more stays under the box. A phone (one
    // column) scrolls the page as before. Worked out again when the tiles come, the register is drawn, or the screen
    // turns or changes size.
    var BOX_MIN = 280;
    var fit = function () {
        var p = panel();
        var b = body();
        if (!p || !b) { return; }
        var sale = document.getElementById('overall_sale');
        var beside = !!sale && sale.offsetParent !== null && sale.getBoundingClientRect().left >= p.getBoundingClientRect().right - 1;
        if (!beside) {
            p.classList.remove('is-boxed');
            p.style.removeProperty('--rpos-tiles-h');
            return;
        }
        // the box's top as the page stands at its own top, and what has to fit under it on the same screen
        var top = b.getBoundingClientRect().top + window.scrollY;
        var foot = p.querySelector('.rpos-tiles-foot');
        var under = parseFloat(getComputedStyle(p).paddingBottom) || 0;
        if (foot) { under += foot.getBoundingClientRect().height + (parseFloat(getComputedStyle(foot).marginTop) || 0); }
        var height = Math.max(BOX_MIN, Math.floor(window.innerHeight - top - under - 16));
        p.style.setProperty('--rpos-tiles-h', height + 'px');
        p.classList.add('is-boxed');
    };
    var fitSoon: number | null = null;
    var refit = function () {
        if (fitSoon) { return; }
        var now = function () { fitSoon = null; fit(); };
        fitSoon = window.requestAnimationFrame ? window.requestAnimationFrame(now) : setTimeout(now, 16);
    };
    window.addEventListener('resize', refit);
    window.addEventListener('orientationchange', refit);

    // ---------------------------------------------------------------- the register drawn (first time, after an action)

    var drawn = function () {
        var p = panel();
        if (!p) { return; }
        var host = p.closest('.rpos-tiles-host');
        var location = host ? host.getAttribute('data-rpos-location') : null;
        if (!p.hasAttribute('data-rpos-loaded') && !pending) {
            load(lastTab || '', typed(), 1);
        } else if (location !== null && location !== p.getAttribute('data-rpos-location')) {
            // another branch: its stock, its best sellers
            p.setAttribute('data-rpos-location', location);
            var now = shown();
            load(now.tab, now.q, 1);
        }
        counts();
        fit();
    };

    document.addEventListener('htmx:afterSettle', function (event) {
        if (event.detail.target && event.detail.target.id === 'rpos-register') { drawn(); }
    });

    // ---------------------------------------------------------------- the cashier's moves

    document.addEventListener('click', function (event) {
        if (!(event.target as Element).closest || !panel() || !panel()!.contains(event.target as Node)) { return; }
        var tile = (event.target as Element).closest<HTMLElement>('.rpos-tile');
        if (tile) {
            var code = tile.getAttribute('data-rpos-tile');
            if (!code) { return; }
            document.dispatchEvent(new CustomEvent('rpos:add-item', { detail: { code: code } }));
            // a copy of the tile flies into the cart (#221, rpos-motion.js): onto its line when the sale holds the item
            // already, else to the top of the cart, where a new line comes in
            if (window.rposMotion && window.rposMotion.fly) {
                var id = tile.getAttribute('data-item-id');
                var line = id && /^[0-9]+$/.test(id) ? document.querySelector('#rpos-register tbody.cart-line-group[data-item-id="' + id + '"]') : null;
                var cart = document.querySelector<HTMLTableElement>('#rpos-register #register');
                window.rposMotion.fly(tile, line || (cart && cart.tBodies.length ? cart.tBodies[0] : cart));
            }
            tile.classList.remove('is-added');
            void tile.offsetWidth; // the pulse again on a second quick tap
            tile.classList.add('is-added');
            setTimeout(function () { tile!.classList.remove('is-added'); }, 450);
            return;
        }
        var tab = (event.target as Element).closest('[data-rpos-tab]');
        if (tab && tab.classList.contains('rpos-tiles-tab')) {
            if (tab.classList.contains('is-active')) { return; }
            panel()!.querySelectorAll('.rpos-tiles-tab').forEach(function (t) {
                var on = t === tab;
                t.classList.toggle('is-active', on);
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.setAttribute('tabindex', on ? '0' : '-1');
            });
            var note = panel()!.querySelector('.rpos-tiles-note');
            if (note) { note.remove(); }
            load(tab.getAttribute('data-rpos-tab'), '', 1);
            return;
        }
        var go = (event.target as Element).closest('[data-rpos-tab-go]');
        if (go) { load(go.getAttribute('data-rpos-tab-go'), '', 1); return; }
        var more = (event.target as Element).closest('[data-rpos-tiles-more]');
        if (more) {
            var now = shown();
            load(now.tab, now.q, parseInt(more.getAttribute('data-rpos-tiles-more')!, 10) || 2);
            return;
        }
        if ((event.target as Element).closest('[data-rpos-tiles-clear]')) {
            var b = box();
            if (b) { b.value = ''; b.focus({ preventScroll: true }); }
            clearTimeout(timer!);
            load(lastTab || '', '', 1);
            return;
        }
        if ((event.target as Element).closest('[data-rpos-tiles-retry]')) { retry(); return; }
        if ((event.target as Element).closest('[data-rpos-tiles-new-item]')) {
            var add = document.getElementById('new_item_button');
            if (add) { add.click(); } else { window.location.href = panel()!.getAttribute('data-rpos-tiles-url')!.replace(/sales\/tiles$/, 'items'); }
        }
    });

    // the tabs as a tab list: arrows move along them
    document.addEventListener('keydown', function (event) {
        var tab = event.target && (event.target as Element).closest ? (event.target as Element).closest<HTMLElement>('.rpos-tiles-tab') : null;
        if (!tab || (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft' && event.key !== 'Home' && event.key !== 'End')) { return; }
        var all: HTMLElement[] = Array.prototype.slice.call(tab.parentNode!.querySelectorAll('.rpos-tiles-tab'));
        var i = all.indexOf(tab);
        var next = event.key === 'Home' ? 0 : event.key === 'End' ? all.length - 1 : (i + (event.key === 'ArrowRight' ? 1 : -1) + all.length) % all.length;
        event.preventDefault();
        all[next].focus();
        all[next].click();
        all[next].scrollIntoView({ block: 'nearest', inline: 'nearest' });
    });

    // typing narrows the tiles; the text is taken as it was typed, and the search runs only while the box still holds
    // it (a scan's Enter empties the box first, a tap on a tile puts the hint in it: neither becomes a search)
    document.addEventListener('input', function (event) {
        var b = event.target as HTMLInputElement | null;
        if (!b || !b.matches || !b.matches('#rpos-register #item[data-rpos-tiles-search]')) { return; }
        var term = typed();
        clearTimeout(timer!);
        timer = setTimeout(function () {
            if (typed() !== term || term === shown().q) { return; }
            load(term === '' ? (lastTab || '') : shown().tab, term, 1);
        }, DEBOUNCE);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target && (event.target as Element).matches && (event.target as Element).matches('#rpos-register #item[data-rpos-tiles-search]')) {
            clearTimeout(timer!);
        }
    }, true);

    // a new item saved from the empty shop's "Add an item" (or New Item): the tiles show it
    document.addEventListener('rpos-table-refresh', function (event) {
        if ((event as CustomEvent<TableRefreshDetail | null>).detail && (event as CustomEvent<TableRefreshDetail | null>).detail!.table === 'items' && panel()) {
            var now = shown();
            setTimeout(function () { load(now.tab, now.q, 1); }, 300);
        }
    });

    // the view changed in Profile while on the register (home/register_view): the register opens again in it, once the
    // toast has said so (the sale is kept: it lives in the session)
    document.addEventListener('rpos-register-view', function (event) {
        var reg = document.getElementById('rpos-register');
        var view = (event as CustomEvent<RegisterViewDetail | null>).detail && (event as CustomEvent<RegisterViewDetail | null>).detail!.view;
        var showing = !!panel();
        if (!reg || (document.getElementById('register_wrapper') && showing === (view === 'tiles'))) { return; }
        setTimeout(function () { window.location.reload(); }, 900);
    });

    // back online: what could not load loads now
    window.addEventListener('online', function () {
        var b = body();
        if (b && b.querySelector('.rpos-tiles-state-offline, .rpos-tiles-state-error')) { retry(); }
    });

    // ---------------------------------------------------------------- start

    var start = function () {
        // a register swapped in (#222): a load the old panel was still waiting for is dropped, so the new one loads its own
        var p = panel();
        if (p && !p.hasAttribute('data-rpos-loaded') && pending) { pending.abort(); pending = null; }
        drawn();
    };
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(start);
})();
