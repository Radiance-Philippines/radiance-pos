/*
 * The list tables (modules/table, README there): bootstrap-table's behaviour in the browser, next to HTMX, which
 * fetches the rows. No framework.
 * - dropdowns (columns, export, page size, "[Select]" filters, date range): .open on the group, closed by a click
 *   elsewhere or Esc;
 * - the column chooser, remembered per employee in localStorage (localStorage[employee][list][field]);
 * - row checkboxes, select-all, a click on a row ticks it (clickToSelect), the toolbar's selection buttons enabled
 *   only with a selection;
 * - the sticky header: a copy of the table head fixed at the top of the window while the table scrolls under it, as
 *   wide as the table's own box (bootstrap-table's sticky-header extension; the 1170 px cap is not applied);
 * - phones (< 768 px): each row becomes bootstrap-table's card view, drawn by the rules in widgets.css and
 *   tailwind.css; tapping a card ticks it, its edit button opens the record;
 * - the date range (a daterangepicker: presets beside two calendars), the CSV export of the current filter, the row a
 *   save or a stock change touched lit up for a moment.
 */
(function () {
    'use strict';

    /** A list's column choices (localStorage[employee]["rpos-table:<list>"]): false for a hidden field */
    interface ColumnPrefs { [field: string]: boolean }
    /** One date range's state (pickerOf): max and shown are set as it is made, start, end and left when it opens */
    interface Picker {
        format: string;
        timeFormat: string;
        min: Date;
        max: Date;
        firstDay: number;
        months: string[];
        days: string[];
        /** the boxes' format: the date's, and the time's after it */
        shown: string;
        start: Date;
        /** null while only the start is picked */
        end: Date | null;
        /** the left calendar's month (null until updateMonths) */
        left: Date | null;
    }
    /** A row drawn as a card: its cells, and where each cell's nodes went */
    interface Carded {
        cells: HTMLTableCellElement[];
        moved: [HTMLTableCellElement, HTMLElement][];
    }
    /** The rpos-table-refresh event's detail (the server's HX-Trigger: a form of the slide-over was saved) */
    interface TableRefreshDetail {
        table?: string;
        /** the saved row's id (a few: "id:id") */
        highlight?: string;
    }

    var PHONE = window.matchMedia('(max-width: 767px)');
    var pendingHighlight: { [list: string]: string } = {};

    var each = function <T>(list: ArrayLike<T>, fn: (item: T) => void) { Array.prototype.forEach.call(list, fn); };
    var tableOf = function (el: Element | null) { return el && el.closest ? el.closest('[data-rpos-table]') : null; };

    // ---------------------------------------------------------------- dropdowns
    var closeMenus = function (except: Element | null) {
        each(document.querySelectorAll('[data-rpos-table] .open, .rpos-daterange.open, .fixed-table-pagination .open'), function (group) {
            if (group !== except && !(except && group.contains(except))) {
                group.classList.remove('open');
                var toggle = group.querySelector('[data-toggle="dropdown"]');
                if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
            }
        });
    };

    document.addEventListener('click', function (event) {
        var target = event.target as Element | null;
        if (!target || !target.closest) { return; }
        var toggle = target.closest('[data-toggle="dropdown"]');
        // a list's menus, and the page-size menu of the bar other screens borrow (Table_list::pager: the stock card,
        // Orders > Low stock, #119)
        if (toggle && (tableOf(toggle) || toggle.closest('.fixed-table-pagination'))) {
            var group = toggle.parentElement!;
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
    var prefsKey = function (table: Element) { return table.getAttribute('data-storage-key') || 'rpos'; };

    var loadPrefs = function (table: Element): ColumnPrefs {
        try {
            var all: { [list: string]: ColumnPrefs } = JSON.parse(localStorage.getItem(prefsKey(table)) || '{}');
            return all['rpos-table:' + table.getAttribute('data-rpos-table')] || {};
        } catch (e) { return {}; }
    };

    var savePref = function (table: Element, field: string, shown: boolean) {
        try {
            var key = prefsKey(table);
            var all: { [list: string]: ColumnPrefs } = JSON.parse(localStorage.getItem(key) || '{}');
            var list = 'rpos-table:' + table.getAttribute('data-rpos-table');
            all[list] = all[list] || {};
            all[list][field] = shown;
            localStorage.setItem(key, JSON.stringify(all));
        } catch (e) {}
    };

    var cssEscape = function (value: string) { return window.CSS && CSS.escape ? CSS.escape(value) : value.replace(/["\\]/g, '\\$&'); };

    var applyColumns = function (table: Element) {
        var prefs = loadPrefs(table);
        var rules: string[] = [];
        each(table.querySelectorAll<HTMLInputElement>('.columns .keep-open input[data-field]'), function (box) {
            var field = box.getAttribute('data-field')!;
            var shown = prefs[field] !== false;
            box.checked = shown;
            // two ids, so a hidden column also stays out of the phone cards (their field rule has one id)
            if (!shown) { rules.push('#rpos #' + table.id + ' [data-col="' + cssEscape(field) + '"]'); }
        });
        var style = document.getElementById(table.id + '-columns');
        if (!style) {
            style = document.createElement('style');
            style.id = table.id + '-columns';
            document.head.appendChild(style);
        }
        style.textContent = rules.length ? rules.join(',') + '{display:none !important}' : '';
    };

    var visibleColumns = function (table: Element) {
        var prefs = loadPrefs(table);
        var fields: string[] = [];
        each(table.querySelectorAll('.columns .keep-open input[data-field]'), function (box) {
            if (prefs[box.getAttribute('data-field')!] !== false) { fields.push(box.getAttribute('data-field')!); }
        });
        return fields;
    };

    // ---------------------------------------------------------------- selection
    var syncSelection = function (table: Element) {
        var boxes = table.querySelectorAll<HTMLInputElement>('tbody input[name="ids[]"]');
        var checked = 0;
        each(boxes, function (box) {
            if (box.checked) { checked++; }
            var row = box.closest('tr');
            if (row) { row.classList.toggle('selected', box.checked); }
        });
        each(table.querySelectorAll<HTMLInputElement>('[data-rpos-select-all]'), function (all) {
            all.checked = boxes.length > 0 && checked === boxes.length;
            all.indeterminate = checked > 0 && checked < boxes.length;
        });
        each(table.querySelectorAll<HTMLButtonElement>('[data-rpos-needs-selection]'), function (button) {
            button.disabled = checked === 0;
        });
    };

    document.addEventListener('change', function (event) {
        var target = event.target as HTMLInputElement;
        var table = tableOf(target);
        if (!table) { return; }
        if (target.matches('[data-rpos-select-all]')) {
            each(table.querySelectorAll<HTMLInputElement>('tbody input[name="ids[]"]'), function (box) { box.checked = target.checked; });
            syncSelection(table);
        } else if (target.matches('tbody input[name="ids[]"]')) {
            syncSelection(table);
        } else if (target.matches('.columns .keep-open input[data-field]')) {
            savePref(table, target.getAttribute('data-field')!, target.checked);
            applyColumns(table);
            // a hidden name column hands the headline to the next one (bootstrap-table redraws the cards)
            cards(table, true);
            sticky.rebuild(table);
        } else if (target.closest('[data-rpos-multiselect]')) {
            multiselectLabel(target.closest('[data-rpos-multiselect]')!);
        }
    });

    // clickToSelect: a click on a row (on a phone, anywhere on its card) ticks it; its links and buttons (the card's
    // edit button) do their own thing
    document.addEventListener('click', function (event) {
        var target = event.target as Element | null;
        if (!target || !target.closest) { return; }
        var cell = target.closest('[data-rpos-table] tbody td');
        if (!cell || target.closest('a, button, input, label, select, textarea, [role="button"]')) { return; }
        var row = cell.parentElement!;
        // a compact phone card (Table_list 'compact_cards'): a tap opens the row's action sheet, the select box ticks it
        if (carded.has(row as HTMLTableRowElement) && row.closest('[data-rpos-compact]')) {
            sheet.open(row as HTMLTableRowElement);
            return;
        }
        var box = row.querySelector<HTMLInputElement>('input[name="ids[]"]');
        if (box) {
            box.checked = !box.checked;
            syncSelection(tableOf(row)!);
        }
    });

    // ---------------------------------------------------------------- the toolbar's own controls
    var multiselectLabel = function (widget: Element) {
        var chosen: string[] = [];
        each(widget.querySelectorAll<HTMLInputElement>('input[type="checkbox"]'), function (box) {
            var item = box.closest('li');
            if (item) { item.classList.toggle('selected', box.checked); }
            if (box.checked) { chosen.push(box.parentElement!.textContent.trim()); }
        });
        // data-none and data-count are on every one (Table_list::multiselect, config's general view); replace() writes the
        // count's digits
        var label = chosen.length === 0 ? widget.getAttribute('data-none')! : (chosen.length === 1 ? chosen[0] : widget.getAttribute('data-count')!.replace('{0}', chosen.length as unknown as string));
        var button = widget.querySelector<HTMLElement>('.dropdown-toggle');
        var text = widget.querySelector('.filter-option-inner-inner');
        if (text) { text.textContent = label; }
        if (button) {
            button.title = label;
            button.classList.toggle('bs-placeholder', chosen.length === 0);
        }
    };

    // ---------------------------------------------------------------- date range
    // the daterangepicker (bootstrap-daterangepicker 2.1.27, alwaysShowCalendars, 2010-01-01 to today): a preset
    // applies at once; on the two linked calendars a first click picks the start and a second the end (hovering shows
    // the range), the boxes above them take a typed date, Apply sends the range, Cancel closes. The markup and classes
    // are the plugin's, so public/css/lib/daterangepicker.css and the Radiance rules draw it the same way.
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var pad = function (n: number) { return (n < 10 ? '0' : '') + n; };
    var ymd = function (d: Date) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };
    var hms = function (d: Date) { return pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()); };
    var startOfDay = function (d: Date) { return new Date(d.getFullYear(), d.getMonth(), d.getDate()); };
    var endOfDay = function (d: Date) { return new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59); };
    var monthIndex = function (d: Date) { return d.getFullYear() * 12 + d.getMonth(); };
    // "2026-10-23" or "2026-10-23 13:05:00" (the hidden start_date / end_date, a preset's data-start / data-end)
    var parseValue = function (value: string | null) {
        var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(value || '');
        return m ? new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0)) : null;
    };

    // PHP date() letters of the shop's date and time formats
    var formatDate = function (d: Date, format: string, months: string[]) {
        var h12 = d.getHours() % 12 || 12;
        var map: { [letter: string]: string } = {
            d: pad(d.getDate()), j: String(d.getDate()), m: pad(d.getMonth() + 1), n: String(d.getMonth() + 1),
            Y: String(d.getFullYear()), y: String(d.getFullYear()).slice(-2), F: months[d.getMonth()], M: months[d.getMonth()].slice(0, 3),
            H: pad(d.getHours()), G: String(d.getHours()), h: pad(h12), g: String(h12), i: pad(d.getMinutes()), s: pad(d.getSeconds()),
            A: d.getHours() < 12 ? 'AM' : 'PM', a: d.getHours() < 12 ? 'am' : 'pm'
        };
        var out = '';
        for (var i = 0; i < format.length; i++) {
            var c = format.charAt(i);
            if (c === '\\' && i + 1 < format.length) { out += format.charAt(++i); continue; }
            out += Object.prototype.hasOwnProperty.call(map, c) ? map[c] : c;
        }
        return out;
    };

    // a date typed in that format back to a Date, or null when it does not read as one
    var parseDate = function (text: string, format: string, months: string[]) {
        var pattern = '', keys: string[] = [];
        for (var i = 0; i < format.length; i++) {
            var c = format.charAt(i);
            if ('djmnHGhgis'.indexOf(c) >= 0) { pattern += '(\\d{1,2})'; keys.push(c); }
            else if (c === 'Y') { pattern += '(\\d{4})'; keys.push(c); }
            else if (c === 'y') { pattern += '(\\d{2})'; keys.push(c); }
            else if (c === 'F' || c === 'M') { pattern += '([A-Za-z]+)'; keys.push(c); }
            else if (c === 'A' || c === 'a') { pattern += '([AaPp][Mm])'; keys.push('A'); }
            else if (c === ' ') { pattern += '\\s+'; }
            else { pattern += c.replace(/[.*+?^${}()|[\]\\\/-]/g, '\\$&'); }
        }
        var m = new RegExp('^\\s*' + pattern + '\\s*$').exec(text || '');
        if (!m) { return null; }
        var v = { Y: 0, n: 0, j: 0, H: 0, i: 0, s: 0, A: '' };
        keys.forEach(function (key, index) {
            var part = m![index + 1];
            if (key === 'Y') { v.Y = +part; } else if (key === 'y') { v.Y = 2000 + +part; }
            else if (key === 'm' || key === 'n') { v.n = +part; } else if (key === 'd' || key === 'j') { v.j = +part; }
            else if (key === 'F' || key === 'M') {
                months.forEach(function (name, n) { if (name.toLowerCase().indexOf(part.toLowerCase()) === 0) { v.n = n + 1; } });
            } else if (key === 'i') { v.i = +part; } else if (key === 's') { v.s = +part; } else if (key === 'A') { v.A = part.toUpperCase(); }
            else { v.H = +part; }
        });
        if (v.A === 'PM' && v.H < 12) { v.H += 12; }
        if (v.A === 'AM' && v.H === 12) { v.H = 0; }
        var date = new Date(v.Y, v.n - 1, v.j, v.H, v.i, v.s);
        return v.Y && v.n && v.j && date.getMonth() === v.n - 1 && date.getDate() === v.j ? date : null;
    };

    var pickers = new WeakMap<Element, Picker>();
    var pickerOf = function (widget: Element) {
        var p = pickers.get(widget);
        if (!p) {
            // no attribute: JSON.parse(null) is null, so the fallback
            var json = function (name: string, fallback: string[]): string[] { try { return JSON.parse(widget.getAttribute(name) as string) || fallback; } catch (e) { return fallback; } };
            p = {
                format: widget.getAttribute('data-format') || 'm/d/Y',
                timeFormat: widget.getAttribute('data-time-format') || '',
                min: parseValue(widget.getAttribute('data-min')) || new Date(2010, 0, 1),
                firstDay: +(widget.getAttribute('data-first-day') || 0),
                months: json('data-months', MONTHS),
                days: json('data-days', ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'])
            } as Picker;
            p.max = endOfDay(parseValue(widget.getAttribute('data-max')) || new Date());
            p.shown = p.timeFormat ? p.format + ' ' + p.timeFormat : p.format;
            pickers.set(widget, p);
        }
        return p;
    };

    var clamp = function (p: Picker, d: Date) { return d < p.min ? new Date(p.min) : (d > p.max ? new Date(p.max) : d); };
    var valueOf = function (p: Picker, d: Date) { return p.timeFormat ? ymd(d) + ' ' + hms(d) : ymd(d); };

    // the calendars show the start's month and the next one; never a month after today's (updateMonthsInView)
    var updateMonths = function (p: Picker) {
        var inView = function (d: Date) { return p.left && (monthIndex(d) === monthIndex(p.left) || monthIndex(d) === monthIndex(p.left) + 1); };
        if (!(inView(p.start) && (!p.end || inView(p.end)))) {
            p.left = new Date(p.start.getFullYear(), p.start.getMonth(), 1);
        }
        if (monthIndex(p.left!) + 1 > monthIndex(p.max)) {
            p.left = new Date(p.max.getFullYear(), p.max.getMonth() - 1, 1);
        }
    };

    var renderCalendar = function (widget: Element, p: Picker, side: string) {
        var month = side === 'left' ? p.left! : new Date(p.left!.getFullYear(), p.left!.getMonth() + 1, 1);
        var year = month.getFullYear(), m = month.getMonth();
        var daysInLastMonth = new Date(year, m, 0).getDate();
        var dayOfWeek = month.getDay();
        var startDay = daysInLastMonth - dayOfWeek + p.firstDay + 1;
        if (startDay > daysInLastMonth) { startDay -= 7; }
        if (dayOfWeek === p.firstDay) { startDay = daysInLastMonth - 6; }
        var day = new Date(year, m - 1, startDay, 12);
        var lastDay = new Date(year, m + 1, 0);
        var today = ymd(new Date());
        var html = '<table class="table-condensed"><thead><tr>'
            + (side === 'left' && p.min < month ? '<th class="prev available"><i class="glyphicon glyphicon-chevron-left"></i></th>' : '<th></th>')
            + '<th colspan="5" class="month">' + p.months[m] + ' ' + year + '</th>'
            + (side === 'right' && startOfDay(p.max) > lastDay ? '<th class="next available"><i class="glyphicon glyphicon-chevron-right"></i></th>' : '<th></th>')
            + '</tr><tr>';
        for (var d = 0; d < 7; d++) { html += '<th>' + p.days[(d + p.firstDay) % 7] + '</th>'; }
        html += '</tr></thead><tbody>';
        for (var row = 0; row < 6; row++) {
            html += '<tr>';
            for (var col = 0; col < 7; col++) {
                var key = ymd(day), classes: string[] = [];
                if (key === today) { classes.push('today'); }
                if (day.getDay() === 0 || day.getDay() === 6) { classes.push('weekend'); }
                if (day.getMonth() !== m) { classes.push('off'); }
                var disabled = key < ymd(p.min) || key > ymd(p.max);
                if (disabled) { classes.push('off', 'disabled'); }
                if (key === ymd(p.start)) { classes.push('active', 'start-date'); }
                if (p.end && key === ymd(p.end)) { classes.push('active', 'end-date'); }
                if (p.end && day > p.start && day < p.end) { classes.push('in-range'); }
                if (!disabled) { classes.push('available'); }
                html += '<td class="' + classes.join(' ') + '" data-date="' + key + '">' + day.getDate() + '</td>';
                day = new Date(day.getFullYear(), day.getMonth(), day.getDate() + 1, 12);
            }
            html += '</tr>';
        }
        widget.querySelector('.calendar.' + side + ' .calendar-table')!.innerHTML = html + '</tbody></table>';
    };

    // a shop reporting by date and time: hour (1-12), minute, second and AM / PM under each box (timePicker,
    // timePickerSeconds, 12-hour); the end's are off until an end is picked
    var renderTime = function (widget: Element, p: Picker, side: string) {
        var holder = widget.querySelector('[data-rpos-time="' + side + '"]');
        if (!holder) { return; }
        var d = side === 'left' ? p.start : (p.end || p.start);
        var off = side === 'right' && !p.end ? ' disabled' : '';
        var select = function (cls: string, from: number, to: number, current: number, twoDigits: boolean) {
            var out = '<select class="' + cls + '" data-rpos-local="1"' + off + '>';
            for (var i = from; i <= to; i++) { out += '<option value="' + i + '"' + (i === current ? ' selected' : '') + '>' + (twoDigits ? pad(i) : i) + '</option>'; }
            return out + '</select>';
        };
        var pm = d.getHours() >= 12;
        holder.innerHTML = select('hourselect', 1, 12, d.getHours() % 12 || 12, false) + ' : '
            + select('minuteselect', 0, 59, d.getMinutes(), true) + ' : ' + select('secondselect', 0, 59, d.getSeconds(), true) + ' '
            + '<select class="ampmselect" data-rpos-local="1"' + off + '><option value="AM"' + (pm ? '' : ' selected') + '>AM</option><option value="PM"' + (pm ? ' selected' : '') + '>PM</option></select>';
    };

    var timeOf = function (widget: Element, side: string, fallback: number[]) {
        var holder = widget.querySelector('[data-rpos-time="' + side + '"]');
        var get = function (cls: string) { var el = holder && holder.querySelector<HTMLSelectElement>('.' + cls); return el ? el.value : null; };
        if (!holder || get('hourselect') === null) { return fallback; }
        var hour = +get('hourselect')! % 12 + (get('ampmselect') === 'PM' ? 12 : 0);
        return [hour, +get('minuteselect')!, +get('secondselect')!];
    };

    var updateBoxes = function (widget: Element, p: Picker) {
        each(widget.querySelectorAll<HTMLInputElement>('[data-rpos-box]'), function (box) {
            if (document.activeElement === box) { return; }
            var d = box.getAttribute('data-rpos-box') === 'left' ? p.start : p.end;
            box.value = d ? formatDate(d, p.shown, p.months) : '';
        });
        // the box the next click fills is lit (the plugin's .active): the start once a range is whole, else the end
        each(widget.querySelectorAll('[data-rpos-box]'), function (box) {
            box.classList.toggle('active', (box.getAttribute('data-rpos-box') === 'left') === !!p.end);
        });
        widget.querySelector<HTMLButtonElement>('[data-rpos-apply]')!.disabled = !(p.end && p.start <= p.end);
    };

    // the preset the range is, else Custom (calculateChosenLabel); none while only a start is picked
    var markPreset = function (widget: Element, p: Picker) {
        var items = widget.querySelectorAll('.rpos-daterange-ranges li');
        var found = false;
        each(items, function (item) {
            var b = item.querySelector('[data-start]');
            var on = !!(p.end && b && !found && b.getAttribute('data-start') === valueOf(p, p.start) && b.getAttribute('data-end') === valueOf(p, p.end));
            found = found || on;
            item.classList.toggle('active', on);
        });
        if (p.end && !found && items.length) { items[items.length - 1].classList.add('active'); }
    };

    var render = function (widget: Element) {
        var p = pickerOf(widget);
        renderCalendar(widget, p, 'left');
        renderCalendar(widget, p, 'right');
        if (p.timeFormat) { renderTime(widget, p, 'left'); renderTime(widget, p, 'right'); }
        updateBoxes(widget, p);
        markPreset(widget, p);
    };

    // the menu stays inside the window (the plugin's "opens" placement)
    var place = function (widget: Element) {
        var menu = widget.querySelector<HTMLElement>('.rpos-daterange-menu')!;
        menu.style.left = '';
        var box = menu.getBoundingClientRect();
        var over = box.right - (document.documentElement.clientWidth - 8);
        if (over > 0) { menu.style.left = -Math.min(over, Math.max(0, box.left - 8)) + 'px'; }
    };

    var openPicker = function (widget: Element) {
        var p = pickerOf(widget);
        p.start = clamp(p, parseValue(widget.querySelector<HTMLInputElement>('[data-rpos-start]')!.value) || startOfDay(new Date()));
        p.end = clamp(p, parseValue(widget.querySelector<HTMLInputElement>('[data-rpos-end]')!.value) || p.start);
        if (!p.timeFormat) { p.start = startOfDay(p.start); p.end = endOfDay(p.end); }
        if (p.end < p.start) { p.end = p.timeFormat ? new Date(p.start) : endOfDay(p.start); }
        p.left = null;
        updateMonths(p);
        render(widget);
        place(widget);
    };

    var setRange = function (widget: Element, start: string, end: string, label: string) {
        var startInput = widget.querySelector<HTMLInputElement>('[data-rpos-start]')!;
        widget.querySelector<HTMLInputElement>('[data-rpos-end]')!.value = end;
        startInput.value = start;
        widget.querySelector<HTMLInputElement>('#daterangepicker, input[type="text"]')!.value = label;
        each(widget.querySelectorAll('.rpos-daterange-ranges li'), function (item) {
            var b = item.querySelector('[data-start]');
            item.classList.toggle('active', !!b && b.getAttribute('data-start') === start && b.getAttribute('data-end') === end);
        });
        widget.classList.remove('open');
        startInput.dispatchEvent(new Event('change', { bubbles: true }));
    };

    // a first click picks the start, the next (on or after it) the end (clickDate)
    var pickDay = function (widget: Element, p: Picker, day: Date) {
        if (p.end || day < startOfDay(p.start)) {
            var t = p.timeFormat ? timeOf(widget, 'left', [0, 0, 0]) : [0, 0, 0];
            p.start = clamp(p, new Date(day.getFullYear(), day.getMonth(), day.getDate(), t[0], t[1], t[2]));
            p.end = null;
        } else {
            var e = p.timeFormat ? timeOf(widget, 'right', [23, 59, 59]) : [23, 59, 59];
            p.end = clamp(p, new Date(day.getFullYear(), day.getMonth(), day.getDate(), e[0], e[1], e[2]));
            if (p.end < p.start) { p.end = new Date(p.start); }
        }
        updateMonths(p);
        render(widget);
    };

    // a date typed in a box (formInputsChanged): both boxes must read; an end before the start moves the start
    var typed = function (widget: Element, p: Picker, box: HTMLElement) {
        var start = parseDate(widget.querySelector<HTMLInputElement>('[data-rpos-box="left"]')!.value, p.shown, p.months);
        var end = parseDate(widget.querySelector<HTMLInputElement>('[data-rpos-box="right"]')!.value, p.shown, p.months);
        if (start && end) {
            if (!p.timeFormat) { start = startOfDay(start); end = endOfDay(end); }
            if (box.getAttribute('data-rpos-box') === 'right' && end < start) { start = p.timeFormat ? new Date(end) : startOfDay(end); }
            p.start = clamp(p, start);
            p.end = clamp(p, end < p.start ? (p.timeFormat ? new Date(p.start) : endOfDay(p.start)) : end);
            updateMonths(p);
        }
        box.blur();
        render(widget);
    };

    document.addEventListener('click', function (event) {
        var target = event.target as Element | null;
        if (!target || !target.closest) { return; }
        var widget = target.closest('[data-rpos-daterange]');
        if (!widget) { return; }
        var p = pickerOf(widget);
        if (target.closest('[data-toggle="dropdown"]')) {
            // after the dropdown code has opened or closed it
            setTimeout(function () { if (widget!.classList.contains('open')) { openPicker(widget!); } }, 0);
            return;
        }
        var preset = target.closest('[data-start]');
        var cell = target.closest('td.available');
        if (preset) {
            setRange(widget, preset.getAttribute('data-start')!, preset.getAttribute('data-end')!, preset.getAttribute('data-label')!);
        } else if (target.closest('[data-rpos-custom]')) {
            widget.querySelector<HTMLElement>('[data-rpos-box="left"]')!.focus();
        } else if (cell) {
            pickDay(widget, p, parseValue(cell.getAttribute('data-date'))!);
        } else if (target.closest('th.prev.available')) {
            p.left = new Date(p.left!.getFullYear(), p.left!.getMonth() - 1, 1);
            render(widget);
        } else if (target.closest('th.next.available')) {
            p.left = new Date(p.left!.getFullYear(), p.left!.getMonth() + 1, 1);
            render(widget);
        } else if (target.closest('[data-rpos-apply]')) {
            if (!(p.end && p.start <= p.end)) { return; }
            setRange(widget, valueOf(p, p.start), valueOf(p, p.end), formatDate(p.start, p.shown, p.months) + ' - ' + formatDate(p.end, p.shown, p.months));
        } else if (target.closest('[data-rpos-cancel]')) {
            widget.classList.remove('open');
        }
    });

    // hovering a day while only the start is picked shows the range it would make, and its date in the other box
    // (hoverDate); hovering a preset shows its dates in the boxes (hoverRange). A mouse only: a tap's emulated hover
    // would overwrite the boxes on a phone
    document.addEventListener('pointerover', function (event) {
        if (event.pointerType !== 'mouse') { return; }
        var target = event.target as Element;
        var widget = target && target.closest ? target.closest('[data-rpos-daterange].open') : null;
        if (!widget) { return; }
        var p = pickerOf(widget);
        var cell = target.closest('td.available');
        var preset = target.closest('.rpos-daterange-ranges [data-start]');
        if (cell) {
            var day = parseValue(cell.getAttribute('data-date'))!;
            var box = widget.querySelector<HTMLInputElement>('[data-rpos-box="' + (p.end ? 'left' : 'right') + '"]')!;
            if (document.activeElement !== box) { box.value = formatDate(day, p.shown, p.months); }
            if (!p.end) {
                each(widget.querySelectorAll('.calendar tbody td'), function (td) {
                    var date = td.getAttribute('data-date')!;
                    td.classList.toggle('in-range', (date > ymd(p.start) && date < ymd(day)) || date === ymd(day));
                });
            }
        } else if (preset) {
            var from = parseValue(preset.getAttribute('data-start')), to = parseValue(preset.getAttribute('data-end'));
            if (from && to) {
                widget.querySelector<HTMLInputElement>('[data-rpos-box="left"]')!.value = formatDate(from, p.shown, p.months);
                widget.querySelector<HTMLInputElement>('[data-rpos-box="right"]')!.value = formatDate(to, p.shown, p.months);
            }
        }
    });

    document.addEventListener('pointerout', function (event) {
        if (event.pointerType !== 'mouse') { return; }
        var target = event.target as Element;
        var widget = target && target.closest ? target.closest('[data-rpos-daterange].open') : null;
        if (widget && target.closest('.rpos-daterange-ranges [data-start]') && !(event.relatedTarget && (event.relatedTarget as Element).closest && (event.relatedTarget as Element).closest('.rpos-daterange-ranges [data-start]'))) {
            updateBoxes(widget, pickerOf(widget));
        }
    });

    document.addEventListener('change', function (event) {
        var target = event.target as HTMLElement;
        var widget = target && target.closest ? target.closest('[data-rpos-daterange]') : null;
        if (!widget || !widget.classList.contains('open')) { return; }
        var p = pickerOf(widget);
        if (target.matches('[data-rpos-box]')) {
            typed(widget, p, target);
        } else if (target.matches('.calendar-time select')) {
            // timeChanged: the start's or the end's time
            var side = target.closest('[data-rpos-time]')!.getAttribute('data-rpos-time')!;
            var t = timeOf(widget, side, [0, 0, 0]);
            if (side === 'left') {
                p.start = clamp(p, new Date(p.start.getFullYear(), p.start.getMonth(), p.start.getDate(), t[0], t[1], t[2]));
                if (p.end && p.end < p.start) { p.end = new Date(p.start); }
            } else if (p.end) {
                p.end = clamp(p, new Date(p.end.getFullYear(), p.end.getMonth(), p.end.getDate(), t[0], t[1], t[2]));
                if (p.end < p.start) { p.end = new Date(p.start); }
            }
            render(widget);
        }
    });

    // Enter or Tab in a box reads it (formInputsKeydown); Enter never submits the toolbar
    document.addEventListener('keydown', function (event) {
        var box = event.target && (event.target as Element).matches && (event.target as Element).matches('[data-rpos-box]') ? event.target as HTMLElement : null;
        if (!box || (event.key !== 'Enter' && event.key !== 'Tab')) { return; }
        var widget = box.closest('[data-rpos-daterange]')!;
        if (event.key === 'Enter') { event.preventDefault(); }
        typed(widget, pickerOf(widget), box);
    });

    window.addEventListener('resize', function () {
        each(document.querySelectorAll('[data-rpos-daterange].open'), place);
    });

    // Enter in the search box (or any toolbar field) never reloads the page: the list follows as you type
    document.addEventListener('submit', function (event) {
        if ((event.target as Element).matches && (event.target as Element).matches('[data-rpos-table-form]')) { event.preventDefault(); }
    });

    // CSV export of the current filter, with the columns the person shows
    document.addEventListener('click', function (event) {
        var link = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-export]') : null;
        if (!link) { return; }
        var table = tableOf(link);
        var form = table && table.querySelector<HTMLFormElement>('[data-rpos-table-form]');
        if (!form) { return; }
        event.preventDefault();
        // the toolbar has no file field, so every entry is a string (lib.dom's URLSearchParams takes no FormData)
        var params = new URLSearchParams(new FormData(form) as unknown as string[][]);
        params.delete('daterangepicker');
        params.set('columns', visibleColumns(table!).join(','));
        closeMenus(null);
        window.location.href = link.getAttribute('data-rpos-export') + '?' + params.toString();
    });

    // ---------------------------------------------------------------- sticky header
    var sticky = (function () {
        var frame: number | null = null;

        // inside .fixed-table-body, where bootstrap-table puts it, so the table's head styles apply to the copy
        var holderOf = function (table: Element) {
            var scroller = table.querySelector('.fixed-table-body');
            if (!scroller) { return null; }
            var holder = scroller.querySelector<HTMLElement>(':scope > .sticky-header-container');
            if (!holder) {
                holder = document.createElement('div');
                holder.className = 'sticky-header-container';
                holder.setAttribute('aria-hidden', 'true');
                scroller.insertBefore(holder, scroller.firstChild);
            }
            return holder;
        };

        var rebuild = function (table: Element) {
            var grid = table.querySelector<HTMLTableElement>('[data-rpos-grid]');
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

        var measure = function (table: Element) {
            var grid = table.querySelector<HTMLTableElement>('[data-rpos-grid]');
            var holder = table.querySelector('.fixed-table-body > .sticky-header-container');
            var copy = holder && holder.querySelector('table');
            if (!grid || !copy) { return; }
            copy.style.width = grid.offsetWidth + 'px';
            var from = grid.tHead!.rows[0].cells;
            var to = copy.tHead!.rows[0].cells;
            for (var i = 0; i < from.length && i < to.length; i++) {
                var w = from[i].getBoundingClientRect().width + 'px';
                to[i].style.width = w;
                to[i].style.minWidth = w;
                to[i].style.maxWidth = w;
            }
            copy.tHead!.querySelectorAll<HTMLInputElement>('[data-rpos-select-all]').forEach(function (box, i) {
                var original = grid!.tHead!.querySelectorAll<HTMLInputElement>('[data-rpos-select-all]')[i];
                if (original) { box.checked = original.checked; box.indeterminate = original.indeterminate; }
            });
        };

        var place = function () {
            frame = null;
            each(document.querySelectorAll('[data-rpos-table]'), function (table) {
                var grid = table.querySelector<HTMLTableElement>('[data-rpos-grid]');
                var holder = table.querySelector<HTMLElement>('.fixed-table-body > .sticky-header-container');
                var box = table.querySelector('.fixed-table-container');
                var scroller = table.querySelector('.fixed-table-body');
                if (!grid || !holder || !holder.firstChild || !box || PHONE.matches) { return; }
                var rect = grid.getBoundingClientRect();
                var head = grid.tHead!.getBoundingClientRect();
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
                (holder.firstChild as HTMLTableElement).style.transform = 'translateX(' + (-scroller!.scrollLeft) + 'px)';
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
            if (event.target && (event.target as Element).classList && (event.target as Element).classList.contains('fixed-table-body')) { schedule(); }
        }, { passive: true, capture: true });

        return { rebuild: rebuild, schedule: schedule };
    })();

    // the head copy's select-all ticks the real one
    document.addEventListener('change', function (event) {
        var target = event.target as HTMLInputElement;
        if (!target.matches || !target.matches('.sticky-header-container [data-rpos-select-all]')) { return; }
        var table = tableOf(target);
        var real = table && table.querySelector<HTMLInputElement>('[data-rpos-grid] [data-rpos-select-all]');
        if (real && real !== target) {
            real.checked = target.checked;
            real.dispatchEvent(new Event('change', { bubbles: true }));
        }
    });

    // ---------------------------------------------------------------- phone cards
    // bootstrap-table's card view at 767 px and below (as bootstrap-table 1.18.3 initRow draws it): a row is one cell
    // holding .card-views, with a .card-view per column (the select box first, then each column's title over its value;
    // an empty value leaves an empty .card-view, which the CSS hides). The first shown column whose field ends in
    // "name" is the headline, the untitled ones (edit, receipt, stock...) the action strip. Built here from the
    // server's cells, so the rules in widgets.css and tailwind.css draw the cards; the cells (with the same nodes, so
    // their checkbox and links keep their state) come back when the window widens.
    var carded = new WeakMap<HTMLTableRowElement, Carded>();

    // ---------------------------------------------------------------- the row action sheet (compact phone cards)
    // A compact card (Table_list 'compact_cards') keeps its row's buttons hidden in the card; the ⋯ button or a tap on the
    // card lifts those same buttons (so their htmx and dialog wiring stays) into one bottom sheet, titled with the row's
    // name, and puts them back when it closes: a tap on a button, the backdrop, Escape, or new rows swapped in.
    var sheet = (function () {
        var wrap: HTMLElement | null = null;
        var current: { row: HTMLTableRowElement; holder: HTMLElement; opener: Element | null } | null = null;

        var build = function () {
            wrap = document.createElement('div');
            wrap.className = 'rpos-sheet-wrap';
            wrap.hidden = true;
            wrap.innerHTML = '<div class="rpos-sheet-backdrop" data-rpos-sheet-close></div>'
                + '<div class="rpos-sheet" role="dialog" aria-modal="true" tabindex="-1">'
                + '<span class="rpos-sheet-grab" aria-hidden="true"></span><p class="rpos-sheet-title"></p><div class="rpos-sheet-list"></div></div>';
            document.body.appendChild(wrap); // inside <body>: its hx-headers carry the CSRF token
            wrap.addEventListener('click', function (event) {
                var target = event.target as Element;
                if (target.closest('[data-rpos-sheet-close]')) { close(); return; }
                // a tap on one of the actions: the button does its own thing first (a dialog, a confirm), then the sheet goes
                if (target.closest('.rpos-sheet-list button, .rpos-sheet-list a')) { window.setTimeout(function () { close(); }, 0); }
            });
            return wrap;
        };

        var open = function (row: HTMLTableRowElement) {
            var holder = row.querySelector<HTMLElement>('.rpos-card-actions');
            if (!holder || holder.children.length === 0) { return; }
            var box = wrap || build();
            if (current) { close(); }
            var opener = row.querySelector('[data-rpos-row-more]');
            var name = row.querySelector('.card-view-headline .card-view-value');
            var more = holder.querySelector<HTMLElement>('[data-rpos-more]');
            box.querySelector('.rpos-sheet-title')!.textContent = name ? name.textContent!.trim() : '';
            box.querySelector('.rpos-sheet')!.setAttribute('aria-label', more ? more.getAttribute('data-rpos-more')! : '');
            var list = box.querySelector('.rpos-sheet-list')!;
            while (holder.firstChild) { list.appendChild(holder.firstChild); }
            current = { row: row, holder: holder, opener: opener };
            box.hidden = false;
            document.documentElement.classList.add('rpos-sheet-open');
            var first = list.querySelector<HTMLElement>('button:not([disabled]), a');
            window.requestAnimationFrame(function () { box.classList.add('is-open'); if (first) { first.focus(); } });
        };

        var close = function (row?: HTMLTableRowElement) {
            if (!current || !wrap || (row && current.row !== row)) { return; }
            var list = wrap.querySelector('.rpos-sheet-list')!;
            while (list.firstChild) { current.holder.appendChild(list.firstChild); }
            wrap.classList.remove('is-open');
            wrap.hidden = true;
            document.documentElement.classList.remove('rpos-sheet-open');
            var opener = current.opener as HTMLElement | null;
            current = null;
            if (opener && document.body.contains(opener) && !document.querySelector('dialog[open]')) { opener.focus(); }
        };

        document.addEventListener('click', function (event) {
            var button = (event.target as Element | null) && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-row-more]') : null;
            var row = button && button.closest('tr');
            if (row) { open(row as HTMLTableRowElement); }
        });
        document.addEventListener('keydown', function (event) {
            if (!current || !wrap) { return; }
            if (event.key === 'Escape') { event.stopPropagation(); close(); return; }
            if (event.key === 'Tab') {
                var items = Array.prototype.slice.call(wrap.querySelectorAll('.rpos-sheet-list button:not([disabled]), .rpos-sheet-list a')) as HTMLElement[];
                if (items.length === 0) { return; }
                var at = items.indexOf(document.activeElement as HTMLElement);
                var next = event.shiftKey ? (at <= 0 ? items.length - 1 : at - 1) : (at === items.length - 1 ? 0 : at + 1);
                event.preventDefault();
                items[next].focus();
            }
        }, true);
        // the rows are about to be replaced: the buttons go back first
        document.addEventListener('htmx:beforeSwap', function () { close(); });

        return { open: open, close: close };
    })();

    var cardTitles = function (grid: HTMLTableElement) {
        var titles: { [field: string]: string } = {};
        each(grid.tHead ? grid.tHead.querySelectorAll('th[data-col]') : [], function (th) {
            var inner = th.querySelector('.th-inner');
            titles[th.getAttribute('data-col')!] = (inner ? inner.textContent : '').trim();
        });
        return titles;
    };

    // the headline: the first visible field matching /name$/i
    var headlineOf = function (table: Element, grid: HTMLTableElement) {
        var prefs = loadPrefs(table);
        var found = null as string | null; // set in the loop below (a plain annotation would stay null after it)
        each(grid.tHead ? grid.tHead.querySelectorAll('th[data-col]') : [], function (th) {
            var field = th.getAttribute('data-col')!;
            if (found === null && prefs[field] !== false && /name$/i.test(field)) { found = field; }
        });
        return found;
    };

    var toCard = function (row: HTMLTableRowElement, titles: { [field: string]: string }, headline: string | null, span: number) {
        var cells: HTMLTableCellElement[] = Array.prototype.slice.call(row.cells);
        var moved: [HTMLTableCellElement, HTMLElement][] = [];
        var td = document.createElement('td');
        var views = document.createElement('div');
        td.colSpan = span;
        views.className = 'card-views';
        var compact = !!row.closest('[data-rpos-compact]');
        cells.forEach(function (cell) {
            if (cell.getAttribute('data-card') === 'line') {
                // a compact card's one muted scan line (the cell stays where it is: it comes back with the row)
                if (compact && cell.textContent!.trim() !== '') {
                    var line = document.createElement('div');
                    line.className = 'card-view card-view-line';
                    line.textContent = cell.textContent!.trim();
                    views.appendChild(line);
                }
                return;
            }
            var view = document.createElement('div');
            var holder: HTMLElement = view;
            if (cell.classList.contains('bs-checkbox')) {
                view.className = 'card-view' + (cell.classList.contains('print_hide') ? ' print_hide' : '');
            } else {
                var field = cell.getAttribute('data-col') || '';
                var title = titles[field] || '';
                // compact: only the headline and the actions; every other field's cell stays out of the card
                if (compact && title !== '' && field !== headline) { return; }
                view.className = 'card-view' + (field === headline ? ' card-view-headline' : '') + (title === '' ? ' card-view-action' : '');
                // the column chooser's rule hides it with its cell ([data-col])
                view.setAttribute('data-col', field);
                if (cell.firstChild) {
                    var label = document.createElement('span');
                    label.className = 'card-view-title';
                    label.textContent = title;
                    holder = document.createElement('span');
                    holder.className = 'card-view-value';
                    view.appendChild(label);
                    view.appendChild(holder);
                }
            }
            if (compact && !cell.classList.contains('bs-checkbox') && (titles[cell.getAttribute('data-col') || ''] || '') === '') {
                // the actions wait, hidden, in the card; the ⋯ button opens them in the bottom sheet
                holder = document.createElement('div');
                holder.className = 'rpos-card-actions';
                holder.hidden = true;
                view.appendChild(holder);
                while (cell.firstChild) { holder.appendChild(cell.firstChild); }
                var more = holder.querySelector<HTMLElement>('[data-rpos-more]');
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'rpos-row-more';
                button.setAttribute('data-rpos-row-more', '');
                button.setAttribute('aria-haspopup', 'dialog');
                button.setAttribute('aria-label', more ? more.getAttribute('data-rpos-more')! : '');
                button.innerHTML = '<span class="glyphicon glyphicon-option-horizontal rpos-icon" aria-hidden="true"></span>';
                view.appendChild(button);
                moved.push([cell, holder]);
                views.appendChild(view);
                return;
            }
            while (cell.firstChild) { holder.appendChild(cell.firstChild); }
            moved.push([cell, holder]);
            views.appendChild(view);
        });
        td.appendChild(views);
        carded.set(row, { cells: cells, moved: moved });
        row.textContent = '';
        row.appendChild(td);
    };

    var fromCard = function (row: HTMLTableRowElement) {
        var saved = carded.get(row);
        if (!saved) { return; }
        sheet.close(row);
        saved.moved.forEach(function (pair) {
            while (pair[1].firstChild) { pair[0].appendChild(pair[1].firstChild); }
        });
        row.textContent = '';
        saved.cells.forEach(function (cell) { row.appendChild(cell); });
        carded.delete(row);
    };

    // a list's rows as cards on a phone, as table cells otherwise; rebuild: draw the cards again (columns changed)
    var cards = function (table: Element, rebuild: boolean) {
        var grid = table.querySelector<HTMLTableElement>('[data-rpos-grid]');
        var body = grid && grid.tBodies[0];
        var container = grid && grid.closest('.fixed-table-container');
        if (!body || !container) { return; }
        var phone = PHONE.matches;
        // bootstrap-table's resetView: also styles the empty list's message (the dashed box)
        container.classList.toggle('has-card-view', phone);
        each(body.rows, function (row) {
            if (carded.has(row) && (!phone || rebuild)) { fromCard(row); }
        });
        if (!phone) { return; }
        var titles = cardTitles(grid!);
        var headline = headlineOf(table, grid!);
        var span = grid!.tHead && grid!.tHead.rows[0] ? grid!.tHead.rows[0].cells.length : 1;
        each(body.rows, function (row) {
            if (row.hasAttribute('data-index') && !carded.has(row)) { toCard(row, titles, headline, span); }
        });
    };

    // ---------------------------------------------------------------- after every load of rows
    var highlight = function (table: Element) {
        var ids = pendingHighlight[table.getAttribute('data-rpos-table')!];
        if (!ids) { return; }
        delete pendingHighlight[table.getAttribute('data-rpos-table')!];
        String(ids).split(':').forEach(function (id) {
            each(table.querySelectorAll<HTMLTableRowElement>('tbody tr[data-uniqueid="' + cssEscape(id) + '"]'), function (row) {
                row.classList.remove('rpos-highlight');
                void row.offsetWidth;
                row.classList.add('rpos-highlight');
            });
        });
    };

    var init = function () {
        each(document.querySelectorAll('[data-rpos-table]'), function (table) {
            applyColumns(table);
            cards(table, false);
            syncSelection(table);
            each(table.querySelectorAll('[data-rpos-multiselect]'), multiselectLabel);
            sticky.rebuild(table);
            highlight(table);
        });
        sticky.schedule();
    };

    document.addEventListener('rpos-table-refresh', function (event) {
        var detail = (event as CustomEvent<TableRefreshDetail | null>).detail || {};
        if (detail.table && detail.highlight) { pendingHighlight[detail.table] = detail.highlight; }
    });

    // new rows become cards as they are swapped in, before the browser paints them (settling comes 20 ms later)
    document.addEventListener('htmx:afterSwap', function (event) {
        var table = tableOf(event.target as Element);
        if (table) { cards(table, false); }
    });

    document.addEventListener('htmx:afterSettle', function (event) {
        if (tableOf(event.target as Element) || (event.target && (event.target as Element).id && /-body$/.test((event.target as Element).id))) { init(); }
    });

    if (PHONE.addEventListener) {
        PHONE.addEventListener('change', function () { init(); });
    }

    // now and on every page swapped in (#222, public/js/rpos-boost.js)
    window.rposPage(init);
})();
