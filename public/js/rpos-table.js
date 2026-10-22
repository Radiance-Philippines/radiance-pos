/*
 * The list tables (modules/table, README there): what bootstrap-table did in the browser for RadOSPOS's lists
 * (public/js/manage_tables.js there), next to HTMX, which fetches the rows. No framework.
 * - dropdowns (columns, export, page size, "[Select]" filters, date range): .open on the group, closed by a click
 *   elsewhere or Esc;
 * - the column chooser, remembered per employee in localStorage like OSPOS (localStorage[employee][list][field]);
 * - row checkboxes, select-all, a click on a row ticks it (clickToSelect), the toolbar's selection buttons enabled
 *   only with a selection;
 * - the sticky header: a copy of the table head fixed at the top of the window while the table scrolls under it, as
 *   wide as the table's own box (bootstrap-table's sticky-header extension; the 1170 px cap is not applied);
 * - phones (< 768 px): rows are cards (CSS); tapping a card opens its record;
 * - the date range presets / custom From-To, the CSV export of the current filter, the row a save or a stock change
 *   touched lit up for a moment (OSPOS's highlight_row).
 */
(function () {
    'use strict';

    var PHONE = window.matchMedia('(max-width: 767px)');
    var pendingHighlight = {};

    var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };
    var tableOf = function (el) { return el && el.closest ? el.closest('[data-rpos-table]') : null; };

    // ---------------------------------------------------------------- dropdowns
    var closeMenus = function (except) {
        each(document.querySelectorAll('[data-rpos-table] .open, .rpos-daterange.open'), function (group) {
            if (group !== except && !(except && group.contains(except))) {
                group.classList.remove('open');
                var toggle = group.querySelector('[data-toggle="dropdown"]');
                if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
            }
        });
    };

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) { return; }
        var toggle = target.closest('[data-toggle="dropdown"]');
        if (toggle && tableOf(toggle)) {
            var group = toggle.parentElement;
            var open = !group.classList.contains('open');
            closeMenus(group);
            group.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            event.preventDefault();
            return;
        }
        if (target.closest('.keep-open .dropdown-menu, .rpos-multiselect .dropdown-menu, .rpos-daterange .dropdown-menu')) {
            return;
        }
        closeMenus(null);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { closeMenus(null); }
    });

    // ---------------------------------------------------------------- columns
    var prefsKey = function (table) { return table.getAttribute('data-storage-key') || 'rpos'; };

    var loadPrefs = function (table) {
        try {
            var all = JSON.parse(localStorage.getItem(prefsKey(table)) || '{}');
            return all['rpos-table:' + table.getAttribute('data-rpos-table')] || {};
        } catch (e) { return {}; }
    };

    var savePref = function (table, field, shown) {
        try {
            var key = prefsKey(table);
            var all = JSON.parse(localStorage.getItem(key) || '{}');
            var list = 'rpos-table:' + table.getAttribute('data-rpos-table');
            all[list] = all[list] || {};
            all[list][field] = shown;
            localStorage.setItem(key, JSON.stringify(all));
        } catch (e) {}
    };

    var cssEscape = function (value) { return window.CSS && CSS.escape ? CSS.escape(value) : value.replace(/["\\]/g, '\\$&'); };

    var applyColumns = function (table) {
        var prefs = loadPrefs(table);
        var rules = [];
        each(table.querySelectorAll('.columns .keep-open input[data-field]'), function (box) {
            var field = box.getAttribute('data-field');
            var shown = prefs[field] !== false;
            box.checked = shown;
            // two ids, so a hidden column also stays out of the phone cards (their field rule has one id)
            if (!shown) { rules.push('#ospos #' + table.id + ' [data-col="' + cssEscape(field) + '"]'); }
        });
        var style = document.getElementById(table.id + '-columns');
        if (!style) {
            style = document.createElement('style');
            style.id = table.id + '-columns';
            document.head.appendChild(style);
        }
        style.textContent = rules.length ? rules.join(',') + '{display:none !important}' : '';
    };

    var visibleColumns = function (table) {
        var prefs = loadPrefs(table);
        var fields = [];
        each(table.querySelectorAll('.columns .keep-open input[data-field]'), function (box) {
            if (prefs[box.getAttribute('data-field')] !== false) { fields.push(box.getAttribute('data-field')); }
        });
        return fields;
    };

    // ---------------------------------------------------------------- selection
    var syncSelection = function (table) {
        var boxes = table.querySelectorAll('tbody input[name="ids[]"]');
        var checked = 0;
        each(boxes, function (box) {
            if (box.checked) { checked++; }
            var row = box.closest('tr');
            if (row) { row.classList.toggle('selected', box.checked); }
        });
        each(table.querySelectorAll('[data-rpos-select-all]'), function (all) {
            all.checked = boxes.length > 0 && checked === boxes.length;
            all.indeterminate = checked > 0 && checked < boxes.length;
        });
        each(table.querySelectorAll('[data-rpos-needs-selection]'), function (button) {
            button.disabled = checked === 0;
        });
    };

    document.addEventListener('change', function (event) {
        var target = event.target;
        var table = tableOf(target);
        if (!table) { return; }
        if (target.matches('[data-rpos-select-all]')) {
            each(table.querySelectorAll('tbody input[name="ids[]"]'), function (box) { box.checked = target.checked; });
            syncSelection(table);
        } else if (target.matches('tbody input[name="ids[]"]')) {
            syncSelection(table);
        } else if (target.matches('.columns .keep-open input[data-field]')) {
            savePref(table, target.getAttribute('data-field'), target.checked);
            applyColumns(table);
            sticky.rebuild(table);
        } else if (target.closest('[data-rpos-multiselect]')) {
            multiselectLabel(target.closest('[data-rpos-multiselect]'));
        }
    });

    // clickToSelect, and on a phone a tap on a card opens it
    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) { return; }
        var cell = target.closest('[data-rpos-table] tbody td');
        if (!cell || target.closest('a, button, input, label, select, textarea, [role="button"]')) { return; }
        var row = cell.parentElement;
        if (PHONE.matches) {
            var open = row.querySelector('[data-card="open"] a, [data-card="open"] button');
            if (open) { open.click(); }
            return;
        }
        var box = row.querySelector('input[name="ids[]"]');
        if (box) {
            box.checked = !box.checked;
            syncSelection(tableOf(row));
        }
    });

    // ---------------------------------------------------------------- the toolbar's own controls
    var multiselectLabel = function (widget) {
        var chosen = [];
        each(widget.querySelectorAll('input[type="checkbox"]'), function (box) {
            var item = box.closest('li');
            if (item) { item.classList.toggle('selected', box.checked); }
            if (box.checked) { chosen.push(box.parentElement.textContent.trim()); }
        });
        var label = chosen.length === 0 ? widget.getAttribute('data-none') : (chosen.length === 1 ? chosen[0] : widget.getAttribute('data-count').replace('{0}', chosen.length));
        var button = widget.querySelector('.dropdown-toggle');
        var text = widget.querySelector('.filter-option-inner-inner');
        if (text) { text.textContent = label; }
        if (button) {
            button.title = label;
            button.classList.toggle('bs-placeholder', chosen.length === 0);
        }
    };

    // PHP date() letters of the shop's date format, as the field shows the range
    var showDate = function (ymd, format) {
        var p = ymd.split('-');
        if (p.length !== 3) { return ymd; }
        var map = { d: p[2], j: String(+p[2]), m: p[1], n: String(+p[1]), Y: p[0], y: p[0].slice(-2) };
        return format.replace(/[djmnYy]/g, function (c) { return map[c]; });
    };

    var setRange = function (widget, start, end, label) {
        var startInput = widget.querySelector('[data-rpos-start]');
        widget.querySelector('[data-rpos-end]').value = end;
        startInput.value = start;
        widget.querySelector('#daterangepicker, input[type="text"]').value = label;
        each(widget.querySelectorAll('.rpos-daterange-ranges li'), function (item) {
            var b = item.querySelector('[data-start]');
            item.classList.toggle('active', !!b && b.getAttribute('data-start') === start && b.getAttribute('data-end') === end);
        });
        widget.querySelector('.rpos-daterange-custom').hidden = true;
        widget.classList.remove('open');
        startInput.dispatchEvent(new Event('change', { bubbles: true }));
    };

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) { return; }
        var widget = target.closest('[data-rpos-daterange]');
        if (!widget) { return; }
        var preset = target.closest('[data-start]');
        var custom = widget.querySelector('.rpos-daterange-custom');
        if (preset) {
            setRange(widget, preset.getAttribute('data-start'), preset.getAttribute('data-end'), preset.getAttribute('data-label'));
        } else if (target.closest('[data-rpos-custom]')) {
            custom.hidden = false;
            widget.querySelector('[data-rpos-from]').value = widget.querySelector('[data-rpos-start]').value;
            widget.querySelector('[data-rpos-to]').value = widget.querySelector('[data-rpos-end]').value;
            widget.querySelector('[data-rpos-from]').focus();
        } else if (target.closest('[data-rpos-apply]')) {
            var from = widget.querySelector('[data-rpos-from]').value;
            var to = widget.querySelector('[data-rpos-to]').value;
            if (!from || !to) { return; }
            if (from > to) { var swap = from; from = to; to = swap; }
            var format = widget.getAttribute('data-format') || 'm/d/Y';
            setRange(widget, from, to, showDate(from, format) + ' - ' + showDate(to, format));
        } else if (target.closest('[data-rpos-cancel]')) {
            custom.hidden = true;
            widget.classList.remove('open');
        }
    });

    // Enter in the search box (or any toolbar field) never reloads the page: the list follows as you type
    document.addEventListener('submit', function (event) {
        if (event.target.matches && event.target.matches('[data-rpos-table-form]')) { event.preventDefault(); }
    });

    // CSV export of the current filter, with the columns the person shows
    document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('[data-rpos-export]') : null;
        if (!link) { return; }
        var table = tableOf(link);
        var form = table && table.querySelector('[data-rpos-table-form]');
        if (!form) { return; }
        event.preventDefault();
        var params = new URLSearchParams(new FormData(form));
        params.delete('daterangepicker');
        params.set('columns', visibleColumns(table).join(','));
        closeMenus(null);
        window.location.href = link.getAttribute('data-rpos-export') + '?' + params.toString();
    });

    // ---------------------------------------------------------------- sticky header
    var sticky = (function () {
        var frame = null;

        // inside .fixed-table-body, where bootstrap-table puts it, so the table's head styles apply to the copy
        var holderOf = function (table) {
            var scroller = table.querySelector('.fixed-table-body');
            if (!scroller) { return null; }
            var holder = scroller.querySelector(':scope > .sticky-header-container');
            if (!holder) {
                holder = document.createElement('div');
                holder.className = 'sticky-header-container';
                holder.setAttribute('aria-hidden', 'true');
                scroller.insertBefore(holder, scroller.firstChild);
            }
            return holder;
        };

        var rebuild = function (table) {
            var grid = table.querySelector('[data-rpos-grid]');
            var holder = holderOf(table);
            if (!holder) { return; }
            holder.innerHTML = '';
            holder.classList.remove('fix-sticky');
            holder.style.display = 'none';
            if (!grid || !grid.tHead || PHONE.matches) { return; }
            var copy = document.createElement('table');
            copy.className = grid.className;
            copy.removeAttribute('id');
            copy.appendChild(grid.tHead.cloneNode(true));
            each(copy.querySelectorAll('[id]'), function (el) { el.removeAttribute('id'); });
            holder.appendChild(copy);
            if (window.htmx) { htmx.process(holder); }
            measure(table);
        };

        var measure = function (table) {
            var grid = table.querySelector('[data-rpos-grid]');
            var holder = table.querySelector('.fixed-table-body > .sticky-header-container');
            var copy = holder && holder.querySelector('table');
            if (!grid || !copy) { return; }
            copy.style.width = grid.offsetWidth + 'px';
            var from = grid.tHead.rows[0].cells;
            var to = copy.tHead.rows[0].cells;
            for (var i = 0; i < from.length && i < to.length; i++) {
                var w = from[i].getBoundingClientRect().width + 'px';
                to[i].style.width = w;
                to[i].style.minWidth = w;
                to[i].style.maxWidth = w;
            }
            copy.tHead.querySelectorAll('[data-rpos-select-all]').forEach(function (box, i) {
                var original = grid.tHead.querySelectorAll('[data-rpos-select-all]')[i];
                if (original) { box.checked = original.checked; box.indeterminate = original.indeterminate; }
            });
        };

        var place = function () {
            frame = null;
            each(document.querySelectorAll('[data-rpos-table]'), function (table) {
                var grid = table.querySelector('[data-rpos-grid]');
                var holder = table.querySelector('.fixed-table-body > .sticky-header-container');
                var box = table.querySelector('.fixed-table-container');
                var scroller = table.querySelector('.fixed-table-body');
                if (!grid || !holder || !holder.firstChild || !box || PHONE.matches) { return; }
                var rect = grid.getBoundingClientRect();
                var head = grid.tHead.getBoundingClientRect();
                // under the page's own sticky header (modules/templates), not behind it
                var top = window.radiance_sticky_offset ? window.radiance_sticky_offset() : 0;
                var show = rect.top < top && rect.bottom > top + head.height * 2;
                if (!show) {
                    holder.classList.remove('fix-sticky');
                    holder.style.display = 'none';
                    return;
                }
                var outer = box.getBoundingClientRect();
                holder.classList.add('fix-sticky');
                holder.style.display = 'block';
                holder.style.top = top + 'px';
                holder.style.left = outer.left + 'px';
                holder.style.width = outer.width + 'px';
                holder.firstChild.style.transform = 'translateX(' + (-scroller.scrollLeft) + 'px)';
                measure(table);
            });
        };

        var schedule = function () { if (frame === null) { frame = requestAnimationFrame(place); } };
        window.addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', function () {
            each(document.querySelectorAll('[data-rpos-table]'), rebuild);
            schedule();
        });
        document.addEventListener('scroll', function (event) {
            if (event.target && event.target.classList && event.target.classList.contains('fixed-table-body')) { schedule(); }
        }, { passive: true, capture: true });

        return { rebuild: rebuild, schedule: schedule };
    })();

    // the head copy's select-all ticks the real one
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target.matches || !target.matches('.sticky-header-container [data-rpos-select-all]')) { return; }
        var table = tableOf(target);
        var real = table && table.querySelector('[data-rpos-grid] [data-rpos-select-all]');
        if (real && real !== target) {
            real.checked = target.checked;
            real.dispatchEvent(new Event('change', { bubbles: true }));
        }
    });

    // ---------------------------------------------------------------- after every load of rows
    var highlight = function (table) {
        var ids = pendingHighlight[table.getAttribute('data-rpos-table')];
        if (!ids) { return; }
        delete pendingHighlight[table.getAttribute('data-rpos-table')];
        String(ids).split(':').forEach(function (id) {
            each(table.querySelectorAll('tbody tr[data-uniqueid="' + cssEscape(id) + '"]'), function (row) {
                row.classList.remove('rpos-highlight');
                void row.offsetWidth;
                row.classList.add('rpos-highlight');
            });
        });
    };

    var init = function () {
        each(document.querySelectorAll('[data-rpos-table]'), function (table) {
            applyColumns(table);
            syncSelection(table);
            each(table.querySelectorAll('[data-rpos-multiselect]'), multiselectLabel);
            sticky.rebuild(table);
            highlight(table);
        });
        sticky.schedule();
    };

    document.addEventListener('rpos-table-refresh', function (event) {
        var detail = event.detail || {};
        if (detail.table && detail.highlight) { pendingHighlight[detail.table] = detail.highlight; }
    });

    document.addEventListener('htmx:afterSettle', function (event) {
        if (tableOf(event.target) || (event.target && event.target.id && /-body$/.test(event.target.id))) { init(); }
    });

    if (PHONE.addEventListener) {
        PHONE.addEventListener('change', function () { init(); });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
