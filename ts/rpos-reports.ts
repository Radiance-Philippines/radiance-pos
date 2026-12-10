/*
 * The report pages (modules/reports), their browser part: the inputs, the table, the daterangepicker and Chartist. No
 * framework; HTMX fetches the table's pages and sorts.
 * - the inputs above a report: changing one opens the report with it (the report's segments in its layout's order);
 * - the table scrolls inside its own box, as tall as the window leaves under its inputs with the totals still showing
 *   (radiance_report_height, 768 px and wider); its head stays under the page's sticky menu while the page scrolls;
 * - a detailed report's + / - opens a row's lines; the lines sort with a click on their head;
 * - Print and the Export menu's PDF open the whole table to print; a sale or receiving saved (or deleted) from the
 *   report reloads the report's rows from the engine;
 * - the graphical reports: dashboards drawn on the server (Report_dashboard, Report_charts); here only the tip of a
 *   hovered or tapped mark; on the operations heatmap (#112) the Transactions / Sales amount toggle, and a grid wider
 *   than a phone opening at the first hour with sales.
 * - the Reports page by subject (#187, modules/reports/views/listing.php): "Find a report" hides, 300 ms after the last
 *   key, the rows without every typed word (accents and case ignored) in their names, this language's or English, or
 *   their subject's, and the tiles and parts left empty; nothing left: "No report called …" with the way back to all of
 *   them; Escape or the clear button shows them all again.
 * modules/table (public/js/rpos-table.js) gives the dropdowns, the column chooser, the date range and the CSV-style
 * export links.
 */
(function () {
    'use strict';

    /** The report's inputs (data-values: the server's, by segment name: Report_filters::values, Report_operations_page) */
    interface ReportValues { [segment: string]: string }
    /** A Reports page tile and its rows, with their words folded for Find a report */
    interface FoundRow { el: HTMLElement; text: string }
    interface FoundTile { el: HTMLElement; text: string; parts: NodeListOf<HTMLElement>; rows: FoundRow[] }
    /** A detail row's lines while they sort: each one's place before, so equal ones keep their order */
    type SortedLine = HTMLTableRowElement & { _order: number };

    var PHONE = window.matchMedia('(max-width: 767px)');
    var each = function <T>(list: ArrayLike<T>, fn: (item: T) => void) { Array.prototype.forEach.call(list, fn); };
    var $ = function (id: string) { return document.getElementById(id); };

    // radiance_report_height(): from the top of $top to the bottom of the window, less what is under
    // it ($below) and 16 px; at least $min; none on phones (the page scrolls there)
    var reportHeight = function (top: Element | null, below?: HTMLElement | null, min?: number) {
        if (!top || window.innerWidth < 768) { return null; }
        var rect = top.getBoundingClientRect();
        var under = 0;
        if (below) {
            var style = getComputedStyle(below);
            under = below.offsetHeight + parseFloat((style.marginTop || 0) as string) + parseFloat((style.marginBottom || 0) as string); // parseFloat(0): 0
        }
        return Math.max(min || 300, Math.floor(window.innerHeight - (rect.top + window.scrollY) - under - 16));
    };
    window.radiance_report_height = function (top, below, min) {
        return reportHeight(typeof top === 'string' ? document.querySelector(top) : top, typeof below === 'string' ? document.querySelector<HTMLElement>(below) : below, min);
    };

    // ---------------------------------------------------------------- the inputs
    var filtersForm = function () { return document.querySelector('[data-rpos-report-filters]'); };

    var normalise = function (value: string) {
        if (!value) { return value; }
        value = value.replace('T', ' ');
        return /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(value) ? value + ':00' : value;
    };

    var run = function () {
        var form = filtersForm();
        if (!form) { return; }
        var values: ReportValues = JSON.parse(form.getAttribute('data-values') || '{}');
        var layout: string[] = JSON.parse(form.getAttribute('data-layout') || '[]');
        each(form.querySelectorAll<HTMLSelectElement>('select[name]'), function (select) { values[select.name] = select.value; });
        var start = form.querySelector<HTMLInputElement>('[data-rpos-start]');
        var end = form.querySelector<HTMLInputElement>('[data-rpos-end]');
        if (start && end) {
            values.start = normalise(start.value);
            values.end = normalise(end.value);
        }
        var url = form.getAttribute('data-base') + '/' + layout.map(function (name) {
            return encodeURIComponent(values[name] == null ? '' : values[name]);
        }).join('/');
        // while the next page loads: the table's skeleton (rpos-table.css), the chart's (rpos-motion.css), the totals'
        // figures shimmering in place
        document.body.classList.add('rpos-report-loading');
        if (window.rposMotion) {
            each(document.querySelectorAll('.radiance-report-stats .radiance-stat-value'), function (value) { waiting.push(window.rposMotion.pending(value)); });
        }
        window.location.href = url;
    };
    var waiting: (() => void)[] = [];
    // back to this page from the next one (the browser's page cache): it is not loading any more
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        document.body.classList.remove('rpos-report-loading');
        waiting.forEach(function (stop) { stop(); });
        waiting = [];
    });

    document.addEventListener('change', function (event) {
        var target = event.target as Element | null;
        if (!target || !target.closest || !target.closest('[data-rpos-report-filters]')) { return; }
        if (target.matches('select[name]') || target.matches('[data-rpos-start]')) { run(); }
    });

    // ---------------------------------------------------------------- the table's box
    var tables = function () { return document.querySelectorAll('[data-rpos-report-table]'); };

    var fit = function () {
        each(tables(), function (table) {
            var body = table.querySelector<HTMLElement>('[data-rpos-report-scroll]');
            if (!body) { return; }
            var summary = $('report_summary');
            var total = reportHeight(table.querySelector('.fixed-table-toolbar') || table, summary, 360);
            if (total === null) {
                table.classList.remove('rpos-report-fixed');
                body.style.height = '';
                return;
            }
            var toolbar = table.querySelector<HTMLElement>('.fixed-table-toolbar');
            var pagination = table.querySelector<HTMLElement>('.fixed-table-pagination');
            var height = total - (toolbar ? toolbar.offsetHeight : 0) - (pagination ? pagination.offsetHeight : 0);
            table.classList.add('rpos-report-fixed');
            body.style.height = Math.max(120, height) + 'px';
        });
        sticky.rebuild();
    };

    // ---------------------------------------------------------------- the head under the menu while the page scrolls
    var sticky = (function () {
        var frame: number | null = null;
        var holderOf = function (table: Element) {
            var holder = table.querySelector<HTMLElement>('.rpos-report-sticky');
            if (!holder) {
                holder = document.createElement('div');
                holder.className = 'rpos-report-sticky';
                holder.setAttribute('aria-hidden', 'true');
                var container = table.querySelector('.fixed-table-container');
                if (!container) { return null; }
                container.insertBefore(holder, container.firstChild);
            }
            return holder;
        };
        var rebuild = function () {
            each(tables(), function (table) {
                var grid = table.querySelector<HTMLTableElement>('[data-rpos-report-grid]');
                var holder = holderOf(table);
                if (!holder || !grid || !grid.tHead) { return; }
                holder.innerHTML = '';
                var copy = document.createElement('table');
                copy.className = grid.className;
                copy.appendChild(grid.tHead.cloneNode(true));
                each(copy.querySelectorAll('[id]'), function (el) { el.removeAttribute('id'); });
                holder.appendChild(copy);
                if (window.htmx) { htmx.process(holder); }
            });
            schedule();
        };
        var place = function () {
            frame = null;
            each(tables(), function (table) {
                var grid = table.querySelector<HTMLTableElement>('[data-rpos-report-grid]');
                var holder = table.querySelector<HTMLElement>('.rpos-report-sticky');
                var scroller = table.querySelector('[data-rpos-report-scroll]');
                var copy = holder && holder.firstChild as HTMLTableElement | null;
                if (!grid || !copy || !scroller) { return; }
                var top = window.radiance_sticky_offset ? window.radiance_sticky_offset() : 0;
                var head = grid.tHead!.getBoundingClientRect();
                var box = scroller.getBoundingClientRect();
                var show = head.top < top && box.bottom > top + head.height * 2;
                holder!.classList.toggle('is-shown', show);
                if (!show) { return; }
                holder!.style.top = top + 'px';
                holder!.style.left = box.left + 'px';
                holder!.style.width = box.width + 'px';
                copy.style.width = grid.offsetWidth + 'px';
                copy.style.transform = 'translateX(' + (-scroller.scrollLeft) + 'px)';
                var from = grid.tHead!.rows[0].cells;
                var to = copy.tHead!.rows[0].cells;
                for (var i = 0; i < from.length && i < to.length; i++) {
                    var w = from[i].getBoundingClientRect().width + 'px';
                    to[i].style.width = w;
                    to[i].style.minWidth = w;
                    to[i].style.maxWidth = w;
                    to[i].style.display = getComputedStyle(from[i]).display;
                }
            });
        };
        var schedule = function () { if (frame === null) { frame = requestAnimationFrame(place); } };
        window.addEventListener('scroll', schedule, { passive: true });
        document.addEventListener('scroll', function (event) {
            if (event.target && (event.target as Element).matches && (event.target as Element).matches('[data-rpos-report-scroll]')) { schedule(); }
        }, { passive: true, capture: true });
        return { rebuild: rebuild, schedule: schedule };
    })();

    // ---------------------------------------------------------------- a row's lines
    var setOpen = function (icon: Element, detail: HTMLElement, open: boolean) {
        detail.hidden = !open;
        icon.setAttribute('aria-expanded', open ? 'true' : 'false');
        var glyph = icon.querySelector('.glyphicon');
        if (glyph) { glyph.className = 'glyphicon ' + (open ? 'glyphicon-minus icon-minus' : 'glyphicon-plus icon-plus'); }
    };
    document.addEventListener('click', function (event) {
        var icon = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-report-detail]') : null;
        if (!icon) { return; }
        event.preventDefault();
        var detail = $(icon.getAttribute('aria-controls')!);
        if (!detail) { return; }
        setOpen(icon, detail, !!detail.hidden);
        sticky.schedule();
    });

    // the rows open (by their unique id: the sale, the receiving) when the table's rows are swapped for new ones (the
    // report reloading after a sale or receiving was saved, a sort, a page): the same ones open again, those still
    // there; the table's body keeps no other state. Remembered just before the swap, put back once it has settled.
    var openRows: { [body: string]: string[] } = {};
    document.addEventListener('htmx:beforeSwap', function (event) {
        var body = (event as CustomEvent<{ target?: Element }>).detail && (event as CustomEvent<{ target?: Element }>).detail.target;
        if (!body || !body.id || !body.matches('.rpos-table-body') || !body.closest('[data-rpos-report-table]')) { return; }
        var ids: string[] = [];
        each(body.querySelectorAll('tr[data-uniqueid]'), function (row) {
            var detail = row.nextElementSibling;
            if (detail && detail.classList.contains('detail-view') && !(detail as HTMLElement).hidden) { ids.push(row.getAttribute('data-uniqueid')!); }
        });
        if (ids.length) { openRows[body.id] = ids; } else { delete openRows[body.id]; }
    });
    var reopen = function () {
        Object.keys(openRows).forEach(function (bodyId) {
            var body = $(bodyId);
            var ids = openRows[bodyId];
            delete openRows[bodyId];
            if (!body) { return; }
            each(body.querySelectorAll('tr[data-uniqueid]'), function (row) {
                var detail = row.nextElementSibling as HTMLElement | null;
                var icon = row.querySelector('[data-rpos-report-detail]');
                if (ids.indexOf(row.getAttribute('data-uniqueid')!) >= 0 && detail && icon && detail.classList.contains('detail-view')) { setOpen(icon, detail, true); }
            });
        });
        sticky.schedule();
    };

    // the lines' own sort (bootstrap-table in the detail view: a click sorts ascending, the next one descending)
    var sortLines = function (head: Element) {
        var th = head.closest('th');
        var table = head.closest('table');
        if (!th || !table || !table.tBodies[0]) { return; }
        var index = Array.prototype.indexOf.call((th.parentNode as HTMLTableRowElement).cells, th);
        var asc = !head.classList.contains('asc');
        each(table.tHead!.querySelectorAll('.th-inner'), function (h) { h.classList.remove('asc', 'desc'); h.classList.add('both'); });
        head.classList.remove('both');
        head.classList.add(asc ? 'asc' : 'desc');
        var numeric = th.hasAttribute('data-numeric');
        var rows: SortedLine[] = Array.prototype.slice.call(table.tBodies[0].rows).filter(function (r: HTMLTableRowElement) { return !r.classList.contains('no-records-found'); });
        rows.forEach(function (r, i) { r._order = i; });
        rows.sort(function (a, b) {
            var x = a.cells[index] ? a.cells[index].getAttribute('data-sort') || '' : '';
            var y = b.cells[index] ? b.cells[index].getAttribute('data-sort') || '' : '';
            var c = numeric ? (parseFloat(x) || 0) - (parseFloat(y) || 0) : x.localeCompare(y);
            return (asc ? c : -c) || (a._order - b._order);
        });
        rows.forEach(function (r) { table!.tBodies[0].appendChild(r); });
    };
    document.addEventListener('click', function (event) {
        var head = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-report-lines] thead .th-inner.sortable') : null;
        if (head) { sortLines(head); }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') { return; }
        var head = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-report-lines] thead .th-inner.sortable') : null;
        if (head) { event.preventDefault(); sortLines(head); }
    });

    // ---------------------------------------------------------------- print, refresh
    var queryOf = function (table: Element | null) { return table ? table.querySelector<HTMLFormElement>('[data-rpos-table-form]') : null; };

    var visibleColumns = function (table: Element) {
        var fields: string[] = [];
        each(table.querySelectorAll<HTMLInputElement>('.columns .keep-open input[data-field]'), function (box) {
            if (box.checked) { fields.push(box.getAttribute('data-field')!); }
        });
        return fields;
    };

    document.addEventListener('click', function (event) {
        var link = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-report-print]') : null;
        if (!link) { return; }
        event.preventDefault();
        var table = link.closest('[data-rpos-report-table]') || document.querySelector('[data-rpos-report-table]');
        var form = queryOf(table);
        if (!form) { window.print(); return; }
        // the toolbar has no file field, so every entry is a string (lib.dom's URLSearchParams takes no FormData)
        var params = new URLSearchParams(new FormData(form) as unknown as string[][]);
        params.set('columns', visibleColumns(table!).join(','));
        var open = link.closest('.open');
        if (open) { open.classList.remove('open'); }
        var printable = new URL(link.getAttribute('data-rpos-report-print')!.replace(/\/export\/pdf$/, '/printable'), window.location.href);
        // the page's own links only
        if (printable.origin !== window.location.origin) { return; }
        printable.search = params.toString();
        window.open(printable.href, '_blank');
    });

    var refresh = function () {
        each(tables(), function (table) {
            var form = queryOf(table);
            var body = table.querySelector('.rpos-table-body');
            if (!form || !body || !window.htmx) { return; }
            var values: { [name: string]: FormDataEntryValue } = {};
            new FormData(form).forEach(function (v, k) { values[k] = v; });
            values.refresh = '1';
            // htmx lowercases the verb (ajaxHelper); its types take only the lowercase ones
            htmx.ajax('GET', form.getAttribute('action')!, { target: '#' + body.id, swap: 'outerHTML', values: values });
        });
    };
    document.addEventListener('rpos-table-refresh', function () { setTimeout(refresh, 300); });
    document.addEventListener('rpos-receivings-saved', function () { setTimeout(refresh, 300); });
    // a receiving deleted from the report: the report stays (the receiving screen's script would leave for it)
    window.addEventListener('rpos-receivings-deleted', function (event) {
        if (!document.querySelector('[data-rpos-report-table]')) { return; }
        event.stopPropagation();
        setTimeout(refresh, 300);
    }, true);

    document.addEventListener('htmx:afterSettle', function (event) {
        if (event.target && (event.target as Element).closest && (event.target as Element).closest('[data-rpos-report-table]')) { reopen(); fit(); }
    });

    // ---------------------------------------------------------------- the dashboards' tips (Report_charts)
    // a mark's words ([data-rpos-tip]) beside the pointer on a mouse, under the finger on a tap; the mark and the
    // legend line of the same words light up together (a donut part and its legend line)
    var tip: HTMLElement | null = null;
    var hot: Element[] = [];
    var hideTip = function () {
        if (tip) { tip.hidden = true; }
        each(hot, function (el) { el.classList.remove('is-hot'); });
        hot = [];
    };
    var showTip = function (el: Element, x: number, y: number) {
        var words = el.getAttribute('data-rpos-tip');
        if (!words) { return; }
        if (!tip) {
            tip = document.createElement('div');
            tip.className = 'rpos-rc-tip';
            tip.setAttribute('role', 'status');
            (document.getElementById('rpos') || document.body).appendChild(tip);
        }
        hideTip();
        tip.textContent = words;
        tip.hidden = false;
        var board = el.closest('[data-rpos-report-dashboard]');
        if (board) {
            each(board.querySelectorAll('[data-rpos-tip]'), function (m) {
                if (m.getAttribute('data-rpos-tip') === words) { m.classList.add('is-hot'); hot.push(m); }
            });
        }
        var w = tip.offsetWidth;
        var h = tip.offsetHeight;
        var left = Math.min(Math.max(8, x + 14), window.innerWidth - w - 8);
        var top = y - h - 14 < 8 ? y + 18 : y - h - 14;
        tip.style.left = left + 'px';
        tip.style.top = top + 'px';
    };
    var tipTarget = function (e: MouseEvent) { return (e.target as Element).closest ? (e.target as Element).closest('[data-rpos-report-dashboard] [data-rpos-tip]') : null; };
    document.addEventListener('mousemove', function (e) {
        var el = tipTarget(e);
        if (el) { showTip(el, e.clientX, e.clientY); } else if (tip && !tip.hidden) { hideTip(); }
    });
    document.addEventListener('click', function (e) {
        var el = tipTarget(e);
        if (!el) { hideTip(); return; }
        var r = el.getBoundingClientRect();
        showTip(el, e.clientX || r.left + r.width / 2, e.clientY || r.top);
    });
    window.addEventListener('scroll', hideTip, { passive: true });

    // ---------------------------------------------------------------- the operations heatmap (#112)
    // a grid wider than its box (a tablet, a phone) opens at the first hour the shop is busy (a cell past the lightest
    // step: a stray 1 AM sale does not count; else the first with any sale), the rows' names kept in view (CSS sticky)
    var heatStart = function () {
        each(document.querySelectorAll<HTMLElement>('.rpos-rc-heat-scroll'), function (box) {
            if (box.scrollWidth <= box.clientWidth + 1 || box.scrollLeft > 0 || !box.offsetParent) { return; }
            var first = null as HTMLElement | null; // set in the loop below (a plain annotation would stay null after it)
            var busy = box.querySelectorAll<HTMLElement>('.rpos-rc-heat-cell.rpos-rc-h2, .rpos-rc-heat-cell.rpos-rc-h3, .rpos-rc-heat-cell.rpos-rc-h4, .rpos-rc-heat-cell.rpos-rc-h5');
            each(busy.length ? busy : box.querySelectorAll<HTMLElement>('.rpos-rc-heat-cell:not(.rpos-rc-h0)'), function (c) {
                if (first === null || c.offsetLeft < first.offsetLeft) { first = c; }
            });
            var name = box.querySelector<HTMLElement>('.rpos-rc-heat-row');
            // one hour before it in view too (the quieter start of the day)
            if (first) { box.scrollLeft = Math.max(0, first.offsetLeft - (name ? name.offsetWidth : 0) - first.offsetWidth - 6); }
        });
    };
    // Transactions / Sales amount: both heatmaps are on the page, a click shows the other at once; the address, the
    // inputs (so a new period keeps it) and the Print / CSV links follow. Without a heatmap (an empty period) the link
    // opens the page as it is.
    document.addEventListener('click', function (e) {
        var option = (e.target as Element).closest ? (e.target as Element).closest<HTMLAnchorElement>('[data-rpos-ops-measure-option]') : null;
        var board = document.querySelector('[data-rpos-ops-measure]');
        if (!option || !board) { return; }
        e.preventDefault();
        var measure = option.getAttribute('data-rpos-ops-measure-option')!;
        board.setAttribute('data-rpos-ops-measure', measure);
        each(document.querySelectorAll('[data-rpos-ops-measure-option]'), function (o) {
            o.classList.toggle('is-on', o === option);
            o.setAttribute('aria-pressed', o === option ? 'true' : 'false');
        });
        each(document.querySelectorAll<HTMLAnchorElement>('[data-rpos-ops-link-' + measure + ']'), function (a) { a.href = a.getAttribute('data-rpos-ops-link-' + measure)!; });
        var form = filtersForm();
        if (form) {
            var values: ReportValues = JSON.parse(form.getAttribute('data-values') || '{}');
            values.measure = measure;
            form.setAttribute('data-values', JSON.stringify(values));
        }
        if (window.history && window.history.replaceState) { window.history.replaceState(null, '', option.href); }
        heatStart();
    });

    // ---------------------------------------------------------------- the Reports page: Find a report (#187)
    var SEARCH_DEBOUNCE_MS = 300;
    var fold = function (text: string | null) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    };
    var finder = function () {
        var root = document.querySelector('[data-rpos-rx]');
        // rposReady: this box is already set up (the page swapped in again)
        var find = root ? root.querySelector<HTMLInputElement & { rposReady?: boolean }>('[data-rpos-rx-find]') : null;
        if (!find || find.rposReady) { return; }
        find.rposReady = true;
        var grid = root!.querySelector('[data-rpos-rx-grid]');
        var nothing = root!.querySelector<HTMLElement>('[data-rpos-rx-nomatch]');
        var nothingTitle = root!.querySelector('[data-rpos-rx-nomatch-title]');
        var said = root!.querySelector('[data-rpos-rx-found]');
        var clear = find.parentNode!.querySelector<HTMLElement>('[data-rpos-rx-clear]');
        // Array.prototype.map.call's result is unknown[]: the tiles as built here
        var tiles = Array.prototype.map.call(root!.querySelectorAll('[data-rpos-rx-tile]'), function (tile: HTMLElement): FoundTile {
            return {
                el: tile,
                text: fold(tile.getAttribute('data-find')),
                parts: tile.querySelectorAll('[data-rpos-rx-part]'),
                rows: Array.prototype.map.call(tile.querySelectorAll('[data-rpos-rx-row]'), function (row: HTMLElement): FoundRow {
                    return { el: row, text: fold(row.getAttribute('data-find')) };
                }) as FoundRow[]
            };
        }) as FoundTile[];
        // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
        var timer: number | null = null;
        var filter = function () {
            clearTimeout(timer!);
            var query = find!.value.trim();
            var words = fold(query).split(/\s+/).filter(function (word) { return word !== ''; });
            var shown = 0;
            tiles.forEach(function (tile) {
                var any = false;
                tile.rows.forEach(function (row) {
                    var text = row.text + ' | ' + tile.text;
                    var hit = words.every(function (word) { return text.indexOf(word) !== -1; });
                    row.el.hidden = !hit;
                    if (hit) { any = true; shown++; }
                });
                each(tile.parts, function (part) { part.hidden = part.querySelector('[data-rpos-rx-row]:not([hidden])') === null; });
                tile.el.hidden = !any;
            });
            if (grid) { grid.classList.toggle('is-finding', words.length > 0); }
            if (nothing) { nothing.hidden = shown > 0; }
            if (nothingTitle && shown === 0) { nothingTitle.textContent = (nothingTitle.getAttribute('data-line') || '%s').replace('%s', query); }
            if (said) {
                said.textContent = words.length === 0 ? '' : (shown === 1 ? said.getAttribute('data-one') : (said.getAttribute('data-many') || '').replace('%n', String(shown)));
            }
        };
        var reset = function () {
            find!.value = '';
            if (clear) { clear.hidden = true; }
            filter();
        };
        find.addEventListener('input', function () {
            if (clear) { clear.hidden = find!.value === ''; }
            clearTimeout(timer!);
            timer = setTimeout(filter, SEARCH_DEBOUNCE_MS);
        });
        find.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && find!.value !== '') {
                event.preventDefault();
                reset();
            } else if (event.key === 'Enter') {
                event.preventDefault();
                filter();
            }
        });
        each(root!.querySelectorAll('[data-rpos-rx-clear]'), function (button) {
            button.addEventListener('click', function () {
                reset();
                find!.focus();
            });
        });
        // back to the page with the words still in the box (the browser keeps them): the same rows as before
        if (find.value !== '') {
            if (clear) { clear.hidden = false; }
            filter();
        }
    };

    var init = function () {
        fit();
        heatStart();
        finder();
    };
    window.addEventListener('resize', fit);
    if (PHONE.addEventListener) { PHONE.addEventListener('change', fit); }
    window.addEventListener('load', fit);
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(init);
})();
