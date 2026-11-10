/*
 * Orders to suppliers (modules/orders, #77, #78): Print on an order's page; on Start from Low stock, a group's tick
 * ticks or clears its lines, an unticked line is drawn faded, and Enter in a quantity box does not create the orders
 * (only the Create button does). HTMX redraws the lines when a setting changes; this file only listens on document,
 * so it keeps working across the swaps.
 * The ticks of every page (owner, 2026-10-26: "yes" to keeping them across pages; #119): what was ticked, unticked or
 * typed is kept for this tab and shop (sessionStorage, per settings), every page shows it, "N ticked across pages"
 * counts every line (each as suggested unless changed) and Clear unticks them all; Create posts the whole set in one
 * field ("ticked", checked line by line by Orders::create). A tab's kept ticks go once its orders are made.
 */
(function () {
    'use strict';

    /** A line as suggested (#rpos-suggest-lines, Orders: low_stock_rows.php): [item id, ticked 1/0, packs] */
    type SuggestLine = [number, number, string];
    /** What the cashier changed on a line: t ticked 1/0, p the packs typed */
    interface LineChange {
        t?: number;
        p?: string;
    }
    /** The ticks kept for this tab and settings (sessionStorage): the lines changed by item id, the no-supplier choice */
    interface TickState {
        over: Record<string, LineChange>;
        none: string | null;
    }
    interface Ticks {
        key: string;
        lines: SuggestLine[];
        state: TickState;
    }

    document.addEventListener('click', function (event) {
        if ((event.target as Element).closest && (event.target as Element).closest('.rpos-order-page [data-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    var groupOf = function (el: Element) { return el.closest ? el.closest('.rpos-suggest-group') : null; };

    var sync = function (group: Element | null) {
        if (!group) { return; }
        var boxes: HTMLInputElement[] = Array.prototype.slice.call(group.querySelectorAll('input[name="pick[]"]'));
        boxes.forEach(function (box) {
            var row = box.closest('tr');
            if (row) { row.classList.toggle('rpos-suggest-off', !box.checked); }
        });
        var all = group.querySelector<HTMLInputElement>('[data-rpos-check-group]');
        if (all) {
            var on = boxes.filter(function (b) { return b.checked; }).length;
            all.checked = on > 0 && on === boxes.length;
            all.indeterminate = on > 0 && on < boxes.length;
        }
    };

    document.addEventListener('change', function (event) {
        var target = event.target as HTMLInputElement;
        if (target.matches && target.matches('[data-rpos-check-group]')) {
            var group = groupOf(target);
            if (group) {
                group.querySelectorAll<HTMLInputElement>('input[name="pick[]"]').forEach(function (box) { box.checked = target.checked; });
                sync(group);
            }
        } else if (target.matches && target.matches('.rpos-suggest-group input[name="pick[]"]')) {
            sync(groupOf(target));
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && (event.target as HTMLElement).matches && (event.target as HTMLElement).matches('#rpos-suggest-create input[type="text"]')) {
            event.preventDefault();
            (event.target as HTMLElement).blur();
        }
    });

    // ---------------------------------------------------------------- the ticks of every page (#119)
    var ticks: Ticks | null = null;   // {key, lines: [[item, ticked, packs], ...] as suggested, state: {over: {item: {t, p}}, none}}

    var readState = function (key: string): TickState {
        try {
            var kept = JSON.parse(window.sessionStorage.getItem(key) || 'null') as TickState | null;
            if (kept && typeof kept.over === 'object' && kept.over !== null) { return kept; }
        } catch (e) { /* no storage: this page's own ticks only */ }
        return { over: {}, none: null };
    };
    var keep = function () {
        if (!ticks) { return; }
        try { window.sessionStorage.setItem(ticks.key, JSON.stringify(ticks.state)); } catch (e) { /* full or off */ }
    };
    // (only called while ticks are kept)
    var changed = function (item: string | number) {
        ticks!.state.over[item] = ticks!.state.over[item] || {};
        return ticks!.state.over[item];
    };
    // every line ticked now (as suggested unless changed) => its quantity
    var tickedLines = function () {
        var out: Record<string, string> = {};
        ticks!.lines.forEach(function (line) {
            var over: LineChange = ticks!.state.over[line[0]] || {};
            if (over.t !== undefined ? over.t : line[1]) {
                out[line[0]] = over.p !== undefined ? over.p : line[2];
            }
        });
        return out;
    };
    var noneSelect = function () { return document.querySelector<HTMLSelectElement>('#rpos-suggest-create select[name="none_supplier"]'); };
    var refresh = function () {
        if (!ticks) { return; }
        var lines = tickedLines();
        var field = document.querySelector<HTMLInputElement>('[data-rpos-suggest-ticked-field]');
        var select = noneSelect();
        if (select) { ticks.state.none = select.value || null; }
        if (field) { field.value = JSON.stringify({ lines: lines, none: ticks.state.none }); }
        var text = document.querySelector('[data-rpos-suggest-ticks-text]');
        if (text) { text.textContent = text.getAttribute('data-template')!.replace('{n}', Object.keys(lines).length.toLocaleString()); }
    };
    var start = function () {
        var el = document.getElementById('rpos-suggest-lines');
        if (!el) { ticks = null; return; }
        var lines: SuggestLine[] = [];
        try { lines = JSON.parse(el.textContent!) || []; } catch (e) { lines = []; }
        var path = window.location.pathname;
        var at = path.indexOf('/orders');
        var key = 'rpos-suggest:' + (at >= 0 ? path.slice(0, at + 1) : '/') + ':' + (el.getAttribute('data-key') || '');
        ticks = { key: key, lines: lines, state: readState(key) };
        // this page's boxes and quantities as kept
        document.querySelectorAll<HTMLInputElement>('#rpos-suggest-rows input[name="pick[]"]').forEach(function (box) {
            var over = ticks!.state.over[box.value];
            if (!over) { return; }
            if (over.t !== undefined) { box.checked = !!over.t; }
            var qty = document.querySelector<HTMLInputElement>('#rpos-suggest-rows input[name="packs[' + box.value + ']"]');
            if (qty && over.p !== undefined) { qty.value = over.p; }
        });
        refresh();
    };

    document.addEventListener('change', function (event) {
        // a tick box, or the no-supplier select (its value)
        var target = event.target as HTMLInputElement;
        if (!ticks || !target.matches) { return; }
        if (target.matches('[data-rpos-check-group]')) {
            var group = groupOf(target);
            if (group) { group.querySelectorAll<HTMLInputElement>('input[name="pick[]"]').forEach(function (box) { changed(box.value).t = box.checked ? 1 : 0; }); }
        } else if (target.matches('#rpos-suggest-rows input[name="pick[]"]')) {
            changed(target.value).t = target.checked ? 1 : 0;
        } else if (target.matches('#rpos-suggest-create select[name="none_supplier"]')) {
            ticks.state.none = target.value || null;
        } else {
            return;
        }
        keep();
        refresh();
    });
    document.addEventListener('input', function (event) {
        var target = event.target as HTMLInputElement;
        var m = ticks && target.matches && target.matches('#rpos-suggest-rows input[name^="packs["]') ? /^packs\[(\d+)\]$/.exec(target.name) : null;
        if (m) {
            changed(m[1]).p = target.value;
            keep();
            refresh();
        }
    });
    document.addEventListener('click', function (event) {
        if (!ticks || !(event.target as Element).closest || !(event.target as Element).closest('[data-rpos-suggest-clear]')) { return; }
        event.preventDefault();
        ticks.lines.forEach(function (line) { changed(line[0]).t = 0; });
        document.querySelectorAll<HTMLInputElement>('#rpos-suggest-rows input[name="pick[]"]').forEach(function (box) { box.checked = false; });
        document.querySelectorAll('.rpos-suggest-group').forEach(sync);
        keep();
        refresh();
    });
    // the orders made (Orders::create answers 204 with HX-Redirect to them): this tab's kept ticks for those settings
    // go, before htmx leaves the page
    document.addEventListener('htmx:beforeOnLoad', function (event) {
        var detail = event.detail || {};
        var xhr = detail.xhr;
        if (ticks && detail.elt && detail.elt.id === 'rpos-suggest-create' && xhr && xhr.status >= 200 && xhr.status < 300 && xhr.getResponseHeader('HX-Redirect')) {
            try { window.sessionStorage.removeItem(ticks.key); } catch (e) { /* nothing kept */ }
        }
    });
    document.addEventListener('htmx:confirm', function (event) {
        if (event.detail && event.detail.elt && event.detail.elt.id === 'rpos-suggest-create') { refresh(); }
    });

    var drawn = function () {
        start();
        document.querySelectorAll('.rpos-suggest-group').forEach(sync);
    };
    document.addEventListener('htmx:afterSwap', drawn);
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(drawn);
})();
