/*
 * Loading states and motion on every screen (owner, 2026-10-24: "apply motions and skeletons to all"), one system:
 * the shapes are the grey bars of public/css/rpos-table.css, the rules are in public/css/rpos-motion.css. HTMX does
 * every load; this file listens on document for its events and puts, where something is on its way:
 * - a skeleton shaped like it, only once the load has taken 0.2 s (a fast one never flashes): rows over a list (the
 *   class rpos-table-loading shows Table_list's own overlay), field bars over a Settings tab or a dialog's part, cards
 *   over the Notice board, three bars as the suggestions under a search box, a cart line on its way, the cart's rows;
 *   figures being worked out again (the register's totals, a list's summary) shimmer in place, so nothing moves;
 * - the content that arrives fades or rises in (150-220 ms): a list's rows, a Settings tab, a dialog's form, the
 *   suggestions opening, a new cart line, the next notices, a tab of a form;
 * - dropdown menus fade out as they close (they drop in by CSS alone); the phone menu (☰) too.
 * Nothing waits for an animation: focus, typing and a scan's Enter go on at once, and with prefers-reduced-motion:
 * reduce nothing moves (the skeletons stand still). window.rposMotion gives the shapes and helpers to the other
 * scripts (rpos-dialog.js, rpos-reports.js, rpos-config.js, rpos-office.js). ES2015, no :has() (Chrome 99 / 109
 * cashier PCs).
 */
(function () {
    'use strict';
    // a shape's markup: how many, and its second word (rows: "cards"; suggest: the list's classes)
    type Shape = (n?: number, extra?: string) => string;
    // what a request's target held before its swap (htmx:beforeSwap), to tell what is new after it
    interface Before { lines?: Record<string, boolean>; messages?: string; open?: boolean; loading?: boolean }
    // a menu fading out as it closes: its timer
    type Fading = Element & { _rposFade?: number };

    var WAIT = 200; // a skeleton only for a load that takes a moment
    var reduced = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
    var each = function <T>(list: ArrayLike<T> | null | undefined, fn: (item: T, i: number) => void) { Array.prototype.forEach.call(list || [], fn); };
    var noop = function () {};
    var SUGGEST = '.rpos-suggest, .rpos-office-suggest, .rpos-kit-suggest';
    var OPTION = '.rpos-suggest-item, .ui-menu-item, [role="option"]';

    // ---------------------------------------------------------------- the shapes
    var bar = function (width: number, extra?: string) { return '<span class="rpos-skeleton-bar" style="width: ' + width + '%' + (extra ? '; ' + extra : '') + '"></span>'; };
    var box = function (extra?: string) { return '<span class="rpos-skeleton-box"' + (extra ? ' style="' + extra + '"' : '') + '></span>'; };
    var pair = function (left: string, right: string) { return '<div class="rpos-skeleton-pair">' + left + right + '</div>'; };
    var times = function (n: number, fn: (i: number) => string) { var html = ''; for (var i = 0; i < n; i++) { html += fn(i); } return html; };
    // the same column widths as Table_list::loading_overlay()
    var ROWS = [[10, 34, 18, 14, 12], [8, 42, 14, 18, 10], [12, 28, 20, 12, 16], [9, 38, 16, 16, 12]];
    var shapes: Record<string, Shape> = {
        // a label over a box, as the dialog's own skeleton
        fields: function (n) {
            var widths = [28, 36, 22, 40, 30, 26, 34];
            return '<div class="rpos-skeleton-fields">' + times(n || 5, function (i) {
                return '<div class="rpos-skeleton-field">' + bar(widths[i % widths.length]) + box() + '</div>';
            }) + '</div>';
        },
        // a table: its head, then rows; "cards": a list's, which are cards on a phone (rpos-table.css), else a table
        // that stays one (a dialog's, the receivings cart)
        rows: function (n, cards) {
            var line = function (widths: number[]) { return widths.map(function (w) { return bar(w); }).join(''); };
            var head = cards === 'cards' ? 'rpos-skeleton-head' : 'rpos-skeleton-thead';
            var row = cards === 'cards' ? 'rpos-skeleton-row' : 'rpos-skeleton-trow';
            return '<div class="' + head + '">' + line([8, 20, 14, 12, 10]) + '</div>'
                + times(n || 6, function (i) { return '<div class="' + row + '">' + line(ROWS[i % ROWS.length]) + '</div>'; });
        },
        // a notice board card: its title, two lines, the date and the badge
        cards: function (n) {
            return times(n || 3, function (i) {
                return '<div class="rpos-skeleton-card">' + bar(i % 2 ? 38 : 52) + '<div class="rpos-skeleton-lines">' + bar(92) + bar(i % 2 ? 58 : 70) + '</div>'
                    + pair(bar(30), box()) + '</div>';
            });
        },
        // a short paragraph
        lines: function (n) {
            var widths = [92, 78, 64, 84];
            return '<div class="rpos-skeleton-lines">' + times(n || 2, function (i) { return bar(widths[i % widths.length]); }) + '</div>';
        },
        // a caption over a small table, twice, under a field (My Remittance)
        tables: function () {
            var table = function (rows: number) {
                return '<div class="rpos-skeleton-table">' + bar(22) + '<div class="rpos-skeleton-table-box">' + shapes.rows(rows) + '</div></div>';
            };
            return shapes.fields(1) + table(2) + table(3);
        },
        // the Notice board: its search and filter over the cards
        board: function () {
            return '<div class="rpos-skeleton-board"><div class="rpos-skeleton-field">' + bar(16) + box() + '</div><div class="rpos-skeleton-field">' + bar(30) + box() + '</div></div>'
                + shapes.cards(2);
        },
        // the suggestions' own list box with three lines in it (classes: the list's own, given by the caller)
        suggest: function (n, list) {
            var widths = [72, 56, 64];
            return '<ul class="' + list + ' rpos-skeleton-suggest" aria-hidden="true">' + times(n || 3, function (i) { return '<li>' + bar(widths[i % 3]) + '</li>'; }) + '</ul>';
        }
    };
    // a shape, or shapes one under the other ("fields+rows": the stock card's fields over its table)
    // every loading state is Sinag (#241; owner, 2026-11-07): the shape names how much room he gets (a suggestion list a
    // small one), his rays turning at 14°/s (rpos-loading.css, rpos-loading.js); a page without his template (a page of
    // its own) keeps the grey shapes
    var SIZES: Record<string, string> = { rows: 'is-rows', fields: 'is-fields', suggest: 'is-small' };
    var skeleton = function (shape?: string, n?: number, extra?: string) {
        var first = String(shape || 'lines').split('+')[0];
        var sun = window.rposLoadingSinag ? window.rposLoadingSinag(first === 'suggest') : null;
        if (sun) {
            var block = document.createElement('div');
            block.className = 'rpos-loading-block' + (SIZES[first] ? ' ' + SIZES[first] : '');
            block.appendChild(sun);
            if (first === 'suggest') {
                return '<ul class="' + (extra || 'rpos-suggest') + ' rpos-skeleton-suggest" aria-hidden="true"><li>' + block.outerHTML + '</li></ul>';
            }
            return block.outerHTML;
        }
        return String(shape || 'lines').split('+').map(function (one) { return (shapes[one] || shapes.lines)(n, extra); }).join('');
    };

    // ---------------------------------------------------------------- the helpers

    // new content comes in (kind: fade = in place of a skeleton, refresh = the same panel with other data, rise =
    // something new, drop = a list opening under its field); the class goes again once it has played
    var enter = function (el: Element | null, kind: RposEnterKind) {
        if (!el || !el.classList || reduced.matches) { return; }
        var name = 'rpos-enter-' + kind;
        var done = function () {
            el.classList.remove(name);
            el.removeEventListener('animationend', end);
        };
        var end = function (event: Event) { if (event.target === el) { done(); } };
        el.classList.add(name);
        el.addEventListener('animationend', end);
        setTimeout(done, 450);
    };

    // the block an overlay can go into: a table part cannot hold one, the block around the table holds it
    var hostOf = function (el: Element) {
        var host = el;
        while (host && host.parentElement && /^(TABLE|THEAD|TBODY|TFOOT|TR|TD|TH)$/.test(host.tagName)) { host = host.parentElement; }
        return host;
    };

    // after 0.2 s, a skeleton of that shape over el (its content stays under it, so nothing moves); returns stop()
    var busy = function <E extends Element>(el: E | null, shape?: string, options?: RposBusyOptions<E>) {
        if (!el || !el.isConnected) { return noop; }
        options = options || {};
        var over: HTMLDivElement | null = null;
        var host: Element | null = null;
        var show = function () {
            timer = null;
            if (!el.isConnected) { return; }
            host = hostOf(el);
            over = document.createElement('div');
            over.className = 'rpos-skeleton-over' + (options.className ? ' ' + options.className : '');
            over.setAttribute('aria-hidden', 'true');
            var count = typeof options.count === 'function' ? options.count(el) : options.count;
            over.innerHTML = skeleton(shape, count, options.extra);
            if (host !== el) {
                // over a table (the cart): its own box, placed in the block around it
                var a = el.getBoundingClientRect();
                var b = host.getBoundingClientRect();
                over.style.inset = 'auto';
                over.style.top = (a.top - b.top - host.clientTop) + 'px';
                over.style.left = (a.left - b.left - host.clientLeft) + 'px';
                over.style.width = a.width + 'px';
                over.style.height = a.height + 'px';
                over.style.borderRadius = getComputedStyle(el).borderRadius;
            }
            host.classList.add('rpos-loading-host');
            host.appendChild(over);
            el.setAttribute('aria-busy', 'true');
        };
        var timer: number | null = setTimeout(show, options.now ? 0 : WAIT);
        return function () {
            if (timer) { clearTimeout(timer); timer = null; }
            if (over) {
                over.remove();
                if (host && !host.querySelector(':scope > .rpos-skeleton-over')) { host.classList.remove('rpos-loading-host'); }
                over = null;
            }
            el.removeAttribute('aria-busy');
        };
    };

    // after 0.2 s, el's figures shimmer in place (or, for a field, a bar fills it); returns stop()
    var pending = function (el: Element | null, className?: string) {
        if (!el) { return noop; }
        var name = className || 'rpos-pending-text';
        var timer: number | null = setTimeout(function () { timer = null; el.classList.add(name); }, WAIT);
        return function () {
            if (timer) { clearTimeout(timer); }
            el.classList.remove(name);
        };
    };

    // ---------------------------------------------------------------- something flying into place
    // a copy of what was tapped flies on an arc to where it goes (#221, ANIMATION_BLUEPRINT.md rule 7: the register's
    // tiles into the cart): across at an even speed while it eases down (or up), shrinking and fading as it lands, in
    // 450 ms. It is under no pointer and nothing waits for it. Nothing flies with less motion, or when either end is off
    // screen (a phone's cart under the tiles). Transforms only, no translate/scale properties (Chrome 99 cashier PCs)
    var FLY = 450;
    var seen = function (r: DOMRect) { return r.width > 0 && r.height > 0 && r.bottom > 0 && r.right > 0 && r.top < window.innerHeight && r.left < window.innerWidth; };
    var fly = function (from: Element | null, to: Element | null) {
        if (reduced.matches || !from || !to || !from.animate || !from.isConnected || !to.isConnected) { return; }
        var a = from.getBoundingClientRect();
        var b = to.getBoundingClientRect();
        if (!seen(a) || !seen(b)) { return; }
        var outer = document.createElement('div');
        outer.className = 'rpos-fly';
        outer.setAttribute('aria-hidden', 'true');
        outer.style.left = a.left + 'px';
        outer.style.top = a.top + 'px';
        outer.style.width = a.width + 'px';
        outer.style.height = a.height + 'px';
        var ghost = from.cloneNode(true) as Element;
        each([ghost].concat(Array.prototype.slice.call(ghost.querySelectorAll('[id], [tabindex]'))), function (n) {
            n.removeAttribute('id');
            n.removeAttribute('tabindex');
        });
        ghost.classList.remove('is-added');
        outer.appendChild(ghost);
        document.body.appendChild(outer);
        // to the start of the line (its name), not the middle of a wide row
        var dx = b.left + Math.min(b.width, 160) / 2 - (a.left + a.width / 2);
        var dy = b.top + Math.min(b.height, 56) / 2 - (a.top + a.height / 2);
        var gone = function () { if (outer.parentNode) { outer.parentNode.removeChild(outer); } };
        outer.animate([{ transform: 'translateX(0)' }, { transform: 'translateX(' + Math.round(dx) + 'px)' }], { duration: FLY, easing: 'linear', fill: 'forwards' });
        var flight = ghost.animate([{ transform: 'none', opacity: 1 }, { transform: 'translateY(' + Math.round(dy) + 'px) scale(.3)', opacity: .5 }], { duration: FLY, easing: 'cubic-bezier(.2, .8, .2, 1)', fill: 'forwards' });
        flight.onfinish = gone;
        setTimeout(gone, FLY + 250);
    };

    window.rposMotion = { WAIT: WAIT, skeleton: skeleton, enter: enter, busy: busy, pending: pending, fly: fly };

    // ---------------------------------------------------------------- what a request has started, stopped with it
    var running = typeof WeakMap === 'function' ? new WeakMap<XMLHttpRequest, (() => void)[]>() : null;
    var track = function (xhr: XMLHttpRequest | undefined, stops: (() => void)[]) {
        if (!stops.length) { return; }
        if (!xhr || !running) { setTimeout(function () { stops.forEach(function (stop) { stop(); }); }, 20000); return; }
        running.set(xhr, (running.get(xhr) || []).concat(stops));
        // a request whose element went away with no one left to hear its end
        setTimeout(function () { finish(xhr); }, 60000);
    };
    var finish = function (xhr: XMLHttpRequest | undefined) {
        var stops = xhr && running ? running.get(xhr) : null;
        if (!stops) { return; }
        running!.delete(xhr!);
        stops.forEach(function (stop) { stop(); });
    };
    document.addEventListener('htmx:afterRequest', function (event) { finish(event.detail && event.detail.xhr); });

    // a Settings tab puts its address in the history: htmx keeps a copy of the page as it was for Back, taken just
    // before the new tab is drawn; that copy must not hold a skeleton or the pill already moved
    var beforeHistory: (() => void)[] = [];
    document.addEventListener('htmx:beforeHistorySave', function () {
        beforeHistory.splice(0).forEach(function (undo) { undo(); });
        each(document.querySelectorAll('.rpos-skeleton-over, .rpos-skeleton-line, .rpos-skeleton-more, .rpos-skeleton-suggest'), function (el) { el.remove(); });
        ['rpos-pending-text', 'rpos-pending-field', 'rpos-leaving', 'rpos-table-loading', 'rpos-loading-host', 'rpos-enter-fade', 'rpos-enter-refresh', 'rpos-enter-rise', 'rpos-enter-drop'].forEach(function (name) {
            each(document.querySelectorAll('.' + name), function (el) { el.classList.remove(name); });
        });
    });

    var swapOf = function (elt: Element) {
        var holder = elt.closest ? elt.closest('[hx-swap]') : null;
        return holder ? (holder.getAttribute('hx-swap') || '').split(' ')[0] : 'innerHTML';
    };

    // ---------------------------------------------------------------- the registers (sales, receivings)
    var lastText = function (cell: HTMLTableCellElement | undefined) {
        for (var node = cell ? cell.lastChild : null; node; node = node.previousSibling) {
            var text = (node.textContent || '').trim();
            if (text !== '') { return text; }
        }
        return '';
    };
    // a line's number cell (2nd) and total cell (2nd from the end), the same in both registers
    var numberOf = function (line: HTMLTableSectionElement) { return line.rows[0] ? lastText(line.rows[0].cells[1]) : ''; };
    var totalOf = function (line: HTMLTableSectionElement) { var row = line.rows[0]; return row && row.cells.length > 1 ? row.cells[row.cells.length - 2] : null; };

    // the cart line on its way: a row (a card where the lines are cards) on top of the cart, where the new line will
    // show, as tall as the line under it
    var lineSkeleton = function () {
        var field = function () { return '<div class="rpos-skeleton-field">' + bar(46, 'height: 8px') + box() + '</div>'; };
        return '<div class="rpos-skeleton-line-main">' + bar(3) + bar(9) + bar(22) + box() + box() + box('width: 14%') + bar(7) + bar(3) + '</div>'
            + '<div class="rpos-skeleton-line-extra">' + bar(16) + '</div>'
            + '<div class="rpos-skeleton-line-card">' + pair('<div class="rpos-skeleton-lines">' + bar(62, 'height: 14px') + bar(36, 'height: 14px') + '</div>', box()) + bar(28)
            + '<div class="rpos-skeleton-line-fields">' + field() + field() + field() + '</div>'
            + '<div class="rpos-skeleton-pair rpos-skeleton-line-total">' + bar(16) + '<span style="display: flex; gap: 10px; align-items: center; width: 40%; justify-content: flex-end">' + bar(60, 'height: 14px') + box() + '</span></div>'
            + bar(30) + '</div>';
    };
    // the register shows its lines as cards (the sales register under 992 px)
    var carded = function (table: Element) { return getComputedStyle(table).display === 'block'; };
    var placeLine = function (register: HTMLElement) {
        var tbody: HTMLTableSectionElement | null = null;
        var empty: HTMLElement | null = null;
        var timer: number | null = setTimeout(function () {
            timer = null;
            var table = register.querySelector<HTMLTableElement>('#register');
            if (!table || !table.isConnected) { return; }
            var head = table.tHead && table.tHead.rows[0] ? table.tHead.rows[0].cells.length : 8;
            var like = table.querySelector<HTMLTableSectionElement>('tbody.cart-line-group');
            var card = carded(table);
            tbody = document.createElement('tbody');
            tbody.className = 'rpos-skeleton-line' + (card ? ' is-card' : '');
            tbody.setAttribute('aria-hidden', 'true');
            tbody.innerHTML = '<tr><td colspan="' + head + '">' + lineSkeleton() + '</td></tr>';
            // the empty cart's message makes way for the line
            empty = table.querySelector<HTMLElement>('#cart_contents');
            if (empty) { empty.style.display = 'none'; }
            table.insertBefore(tbody, table.tBodies[0] || null);
            // as tall as the line under it, so nothing moves when the new line takes its place
            if (like) {
                if (card) {
                    tbody.querySelector<HTMLElement>('.rpos-skeleton-line-card')!.style.height = like.getBoundingClientRect().height + 'px';
                } else if (like.rows[0]) {
                    tbody.querySelector<HTMLElement>('.rpos-skeleton-line-main')!.style.height = like.rows[0].getBoundingClientRect().height + 'px';
                    tbody.querySelector<HTMLElement>('.rpos-skeleton-line-extra')!.style.height = (like.rows[1] ? like.rows[1].getBoundingClientRect().height : 0) + 'px';
                }
            }
        }, WAIT);
        return function () {
            if (timer) { clearTimeout(timer); }
            if (tbody) { tbody.remove(); }
            if (empty) { empty.style.display = ''; }
        };
    };

    var registerBusy = function (register: HTMLElement, elt: Element) {
        var stops: (() => void)[] = [];
        var totals = function () {
            each(register.querySelectorAll('#sale_totals tr > :last-child, #payment_totals tr > :last-child'), function (cell) {
                if (cell.textContent.trim() !== '') { stops.push(pending(cell)); }
            });
        };
        var cart = function () {
            var table = register.querySelector('#register');
            var lines = register.querySelectorAll('.cart-line-group').length;
            if (!table) { return; }
            var card = carded(table);
            stops.push(busy(table, 'rows', { count: Math.max(2, Math.min(6, lines)), extra: card ? 'cards' : '', className: 'rpos-skeleton-bare rpos-skeleton-cart' + (card ? ' is-card' : '') }));
        };
        var line = elt.closest ? elt.closest<HTMLTableSectionElement>('.cart-line-group') : null;
        if (elt.id === 'add_item_form') {
            // a scan or a typed item: one already in the cart adds to its line, any other comes as a new line
            var input = elt.querySelector<HTMLInputElement>('#item');
            // a queued scan (rpos-scan.js) has already left the box
            var value = elt.getAttribute('data-rpos-scan') || (input ? input.value.trim() : '');
            var match: HTMLTableSectionElement | null = null;
            each(register.querySelectorAll<HTMLTableSectionElement>('.cart-line-group'), function (l) { if (!match && value !== '' && numberOf(l) === value) { match = l; } });
            stops.push(match ? pending(totalOf(match)) : placeLine(register));
            totals();
        } else if (line && register.contains(line)) {
            if (elt.matches('.delete_item_button')) {
                line.classList.add('rpos-leaving');
                stops.push(function () { line!.classList.remove('rpos-leaving'); });
            } else {
                stops.push(pending(totalOf(line)));
            }
            totals();
        } else if (elt.closest && elt.closest('#overall_sale') && !elt.matches('#suspend_sale_button, #cancel_sale_button, #cancel_receiving_button')) {
            // the customer, the payments, Complete: the cart stays, the figures change
            totals();
        } else {
            // the mode, the stock location, Suspend, Cancel, Unsuspend: another cart
            cart();
            totals();
        }
        return stops;
    };

    // ---------------------------------------------------------------- a request starts
    var configPills = ''; // the id of the Settings pills a tab was asked from, when they have one (Setup & Conf's)
    document.addEventListener('htmx:beforeSend', function (event) {
        var detail = event.detail || {};
        var elt = detail.elt;
        var target = detail.target as HTMLElement;
        if (!elt || !target || !target.matches || swapOf(elt) === 'none') { return; }
        var stops: (() => void)[] = [];

        if (target.matches('.rpos-table-body')) {
            // a list's or a report's rows (search, sort, page, filters, a delete, a refresh after a save): the rows'
            // skeleton (Table_list::loading_overlay), the summary's figures under it shimmer
            var table = target.closest('.rpos-table');
            if (table) {
                table.classList.add('rpos-table-loading');
                stops.push(function () { table!.classList.remove('rpos-table-loading'); });
            }
            each(document.querySelectorAll('.radiance-report-stats .radiance-stat-value, #payment_summary .summary_row'), function (value) { stops.push(pending(value)); });
        } else if (target.id === 'config_page') {
            // a Settings tab (or one of Setup & Conf's own): field bars over the open tab under those pills, the pill
            // moves at once
            var pills = elt.closest ? elt.closest('.tw-tabs') : null;
            var under = pills && pills.nextElementSibling && pills.nextElementSibling.matches('.tab-content') ? pills.nextElementSibling : null;
            configPills = pills && pills.id ? pills.id : '';
            var pane = (under || target).querySelector<HTMLElement>(':scope > .tab-content > .tab-pane.active, :scope > .tab-pane.active');
            stops.push(busy(pane, 'fields', { count: function (el) { return Math.max(4, Math.min(12, Math.round(el.offsetHeight / 72))); } }));
            var pill = elt.closest ? elt.closest('.tw-tabs > li') : null;
            if (pill && !pill.classList.contains('active')) {
                var was = pill.parentNode!.querySelector(':scope > li.active');
                var back = function () {
                    // a tab that did not come, or the page kept for Back: the pill as it was (a tab that came redrew
                    // the pills)
                    if (pill!.isConnected && was && !was.classList.contains('active')) { pill!.classList.remove('active'); was.classList.add('active'); }
                };
                if (was) { was.classList.remove('active'); }
                pill.classList.add('active');
                stops.push(back);
                beforeHistory.push(back);
            }
        } else if (target.id === 'notice_list') {
            // the Notice board's search or filter: cards over the list
            stops.push(busy(target, 'cards', { count: function (el) { return Math.max(1, Math.min(4, Math.round(el.offsetHeight / 150))); }, className: 'rpos-skeleton-bare' }));
        } else if (elt.matches('.radiance-notice-more')) {
            // "Show more": the next cards' skeleton above the button, where they will be
            var more: HTMLDivElement | null = null;
            var wait = setTimeout(function () {
                if (!elt.isConnected) { return; }
                more = document.createElement('div');
                more.className = 'rpos-skeleton-more';
                more.setAttribute('aria-hidden', 'true');
                more.style.marginBottom = '12px';
                more.innerHTML = skeleton('cards', 2);
                elt.parentNode!.insertBefore(more, elt);
            }, WAIT);
            stops.push(function () { clearTimeout(wait); if (more) { more.remove(); } });
        } else if (target.matches(SUGGEST)) {
            // the suggestions under a search box, opening: their box with three bars (a list already open stays)
            var input = document.getElementById(target.getAttribute('data-for') || '') as HTMLInputElement | null;
            if (input && !target.querySelector(OPTION)) {
                var typed = input.value;
                var list = target.matches('.rpos-suggest') ? 'rpos-suggest-list' : 'ui-menu ui-widget ui-widget-content ui-autocomplete';
                var later = setTimeout(function () {
                    // still wanted: the box still typed in, nothing come yet (a scan's Enter closes it)
                    if (!input!.isConnected || document.activeElement !== input || input!.value !== typed || input!.value.trim() === '' || target.firstElementChild) { return; }
                    target.innerHTML = skeleton('suggest', 3, list);
                }, WAIT);
                stops.push(function () {
                    clearTimeout(later);
                    var held = target.querySelector(':scope > .rpos-skeleton-suggest');
                    if (held) { held.remove(); }
                });
            }
        } else if (target.id === 'rpos-register') {
            stops = stops.concat(registerBusy(target, elt));
        } else if (target.id === 'attributes' && target.closest('#rpos-dialog')) {
            // an item's attributes, after a category or an attribute is picked
            stops.push(busy(target, 'fields', { count: function (el) { return Math.max(1, Math.min(6, el.querySelectorAll('.form-group').length)); } }));
        } else if (target.id === 'rpos-dialog-message' && !(elt.closest && elt.closest('[data-rpos-dialog]'))) {
            // a dialog drawn again from inside (the stock card for another location): its fields and rows over it
            stops.push(busy(target, 'fields+rows', { className: 'rpos-skeleton-bare' }));
        }
        track(detail.xhr, stops);
    });

    // ---------------------------------------------------------------- what arrives comes in
    var before = typeof WeakMap === 'function' ? new WeakMap<Element, Before>() : null;
    var lineSet = function (register: Element) {
        var set: Record<string, boolean> = {};
        each(register.querySelectorAll('.cart-line-group[data-line]'), function (line) { set[line.getAttribute('data-line')!] = true; });
        return set;
    };
    var listRows: Record<string, Record<string, boolean>> = {};
    // a list's rows by their key (Table_list: data-uniqueid)
    var rowKeys = function (body: Element) {
        var keys: Record<string, boolean> = {};
        each(body.querySelectorAll('tr[data-uniqueid]'), function (row) { keys[row.getAttribute('data-uniqueid')!] = true; });
        return keys;
    };
    // other rows than before (a search, a filter, another page): they come in one after the other, 30 ms apart, the
    // tenth and the rest together (#221, ANIMATION_BLUEPRINT.md rule 3; opacity only, as rows take no transform). The
    // same rows redrawn (a refresh, a row changed) come in together from a lighter shade, as before
    var rowsIn = function (tbody: HTMLTableSectionElement, old: Record<string, boolean>) {
        var rows = tbody ? tbody.querySelectorAll<HTMLTableRowElement>('tr[data-uniqueid]') : [];
        var fresh = 0;
        each(rows, function (row) { if (!old[row.getAttribute('data-uniqueid')!]) { fresh++; } });
        if (reduced.matches || rows.length < 2 || fresh * 2 < rows.length) { enter(tbody, 'refresh'); return; }
        each(rows, function (row, i) {
            row.style.setProperty('--rpos-i', String(Math.min(i, 9)));
            row.classList.add('rpos-enter-row');
        });
        setTimeout(function () {
            each(rows, function (row) { row.classList.remove('rpos-enter-row'); row.style.removeProperty('--rpos-i'); });
        }, 9 * 30 + 180 + 60);
    };
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (!target || !target.matches || !before) { return; }
        if (target.matches('.rpos-table-body')) {
            // the list's body is swapped whole (outerHTML): its rows are kept by its id, which the new one has too
            if (target.id) { listRows[target.id] = rowKeys(target); }
        } else if (target.id === 'rpos-register') {
            var messages = target.querySelector('#rpos-register-messages');
            before.set(target, { lines: lineSet(target), messages: messages ? messages.textContent.trim() : '' });
        } else if (target.matches(SUGGEST)) {
            before.set(target, { open: !!target.querySelector(OPTION) });
        } else if (target.id === 'rpos-dialog-message') {
            before.set(target, { loading: !!target.querySelector('.rpos-dialog-loading') });
        }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var el = event.target as Element | null;
        if (!el || !el.matches) { return; }
        var was: Before = before ? before.get(el) || {} : {};
        if (el.matches('.rpos-table-body')) {
            var grid = el.querySelector<HTMLTableElement>('[data-rpos-grid]');
            var keys = el.id ? listRows[el.id] : null;
            if (el.id) { delete listRows[el.id]; }
            if (keys && grid && grid.tBodies[0]) { rowsIn(grid.tBodies[0], keys); } else { enter(grid && grid.tBodies[0], 'refresh'); }
        } else if (el.id === 'config_page') {
            // the tab's content under the pills that were used (a Setup & Conf pill: its own content only)
            var used = configPills ? document.getElementById(configPills) : null;
            enter(used && used.nextElementSibling ? used.nextElementSibling : el.querySelector(':scope > .tab-content'), 'rise');
            configPills = '';
        } else if (el.id === 'rpos-dialog-message') {
            if (was.loading) { enter(el, 'fade'); } else if (!el.querySelector('[data-rpos-dialog-form]')) { enter(el, 'refresh'); }
        } else if (el.matches(SUGGEST)) {
            if (!was.open && el.querySelector(OPTION)) { enter(el.firstElementChild, 'drop'); }
        } else if (el.id === 'notice_list' || el.id === 'attributes') {
            enter(el, 'refresh');
        } else if (el.matches('.notice-item')) {
            enter(el, 'rise');
        } else if (el.id === 'rpos-register') {
            var had = was.lines || {};
            each(el.querySelectorAll('.cart-line-group[data-line]'), function (line) {
                if (was.lines && !had[line.getAttribute('data-line')!]) { enter(line, 'rise'); }
            });
            var messages = el.querySelector('#rpos-register-messages');
            if (messages && messages.firstElementChild && messages.textContent.trim() !== was.messages) { enter(messages, 'fade'); }
        }
        if (before) { before.delete(el); }
    });

    // ---------------------------------------------------------------- tabs of a form (customer, employee, taxes, help)
    var wasActive = false;
    document.addEventListener('click', function (event) {
        var link = event.target && (event.target as Element).closest ? (event.target as Element).closest('a[data-toggle="tab"]') : null;
        var pane = link ? document.getElementById((link.getAttribute('href') || '').replace(/^#/, '')) : null;
        wasActive = !!(pane && pane.classList.contains('active'));
    }, true);
    // on window: after the page's own tab scripts (on document) have shown the pane
    window.addEventListener('click', function (event) {
        var link = event.target && (event.target as Element).closest ? (event.target as Element).closest('a[data-toggle="tab"]') : null;
        var pane = link ? document.getElementById((link.getAttribute('href') || '').replace(/^#/, '')) : null;
        if (pane && !wasActive && pane.classList.contains('active')) { enter(pane, 'rise'); }
    });

    // ---------------------------------------------------------------- menus closing
    // a dropdown (.open on its group, by any of the page's scripts) or the phone menu (.in on a .collapse) that
    // closes stays shown for its fade-out (rpos-motion.css); one opened and closed in the same task (a picker
    // measured, rpos-picker.js) was never painted and is left alone
    var OPEN = /(^|\s)open(\s|$)/;
    var IN = /(^|\s)in(\s|$)/;
    var menuOf = function (el: Element) {
        for (var child = el.firstElementChild; child; child = child.nextElementSibling) {
            if (child.classList.contains('dropdown-menu') && !child.classList.contains('inner')) { return child; }
        }
        return null;
    };
    // a menu grows out of the control that opened it, and goes back into it (#221): its transform-origin is that
    // control's middle, on the menu's edge next to it (one measure, as it opens)
    var originAt = function (el: Element, menu: HTMLElement) {
        var toggle = el.querySelector('[data-toggle="dropdown"], .dropdown-toggle');
        if (!toggle) { return; }
        var m = menu.getBoundingClientRect();
        var t = toggle.getBoundingClientRect();
        if (!m.width || !t.width) { return; }
        var x = Math.max(12, Math.min(m.width - 12, t.left + t.width / 2 - m.left));
        menu.style.transformOrigin = Math.round(x) + 'px ' + (m.top >= t.top + t.height / 2 ? '0' : '100%');
    };
    var fadeOut = function (el: Fading, name: string, ms: number) {
        el.classList.add(name);
        clearTimeout(el._rposFade);
        el._rposFade = setTimeout(function () { el.classList.remove(name); }, ms);
    };
    if (window.MutationObserver && typeof Map === 'function') {
        new MutationObserver(function (records) {
            var first = new Map<Element, string>();
            records.forEach(function (record) { if (!first.has(record.target as Element)) { first.set(record.target as Element, record.oldValue || ''); } });
            first.forEach(function (old, el) {
                if (el.classList.contains('open')) {
                    if (el.classList.contains('rpos-menu-closing')) { el.classList.remove('rpos-menu-closing'); }
                    if (!OPEN.test(old) && !reduced.matches && menuOf(el)) { originAt(el, menuOf(el) as HTMLElement); }
                } else if (OPEN.test(old) && !reduced.matches && menuOf(el)) {
                    fadeOut(el, 'rpos-menu-closing', 130);
                }
                // (classList.remove of a class not there still writes the attribute: guarded, or this would observe itself)
                if (el.classList.contains('collapse')) {
                    if (el.classList.contains('in')) {
                        if (el.classList.contains('rpos-collapse-closing')) { el.classList.remove('rpos-collapse-closing'); }
                    } else if (IN.test(old) && !reduced.matches) {
                        fadeOut(el, 'rpos-collapse-closing', 150);
                    }
                }
            });
        }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['class'], attributeOldValue: true });
    }

    // iOS Safari shows :active (the press) only where a touch listener is
    document.addEventListener('touchstart', noop, { passive: true });
})();
