/*
 * The report pages (modules/reports), what RadOSPOS's report views did in the browser with jQuery, bootstrap-table,
 * the daterangepicker and Chartist (views/reports/filters.php, tabular.php, tabular_details.php, graphical.php,
 * graphs/*.php, public/js/manage_tables.js there). No framework; HTMX fetches the table's pages and sorts.
 * - the inputs above a report: changing one opens the report with it (the URL RadOSPOS built: the report's segments
 *   in its layout's order);
 * - the table scrolls inside its own box, as tall as the window leaves under its inputs with the totals still showing
 *   (radiance_report_height, 768 px and wider); its head stays under the page's sticky menu while the page scrolls;
 * - a detailed report's + / - opens a row's lines; the lines sort with a click on their head;
 * - Print and the Export menu's PDF open the whole table to print; a sale or receiving saved (or deleted) from the
 *   report reloads the report's rows from the engine;
 * - the charts: Chartist with RadOSPOS's options for its line, bar, horizontal bar and pie charts.
 * modules/table (public/js/rpos-table.js) gives the dropdowns, the column chooser, the date range and the CSV-style
 * export links.
 */
(function () {
    'use strict';

    var PHONE = window.matchMedia('(max-width: 767px)');
    var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };
    var $ = function (id) { return document.getElementById(id); };

    // manage_tables.js radiance_report_height(): from the top of $top to the bottom of the window, less what is under
    // it ($below) and 16 px; at least $min; none on phones (the page scrolls there)
    var reportHeight = function (top, below, min) {
        if (!top || window.innerWidth < 768) { return null; }
        var rect = top.getBoundingClientRect();
        var under = 0;
        if (below) {
            var style = getComputedStyle(below);
            under = below.offsetHeight + parseFloat(style.marginTop || 0) + parseFloat(style.marginBottom || 0);
        }
        return Math.max(min || 300, Math.floor(window.innerHeight - (rect.top + window.scrollY) - under - 16));
    };
    window.radiance_report_height = function (top, below, min) {
        return reportHeight(typeof top === 'string' ? document.querySelector(top) : top, typeof below === 'string' ? document.querySelector(below) : below, min);
    };

    // ---------------------------------------------------------------- the inputs
    var filtersForm = function () { return document.querySelector('[data-rpos-report-filters]'); };

    var normalise = function (value) {
        if (!value) { return value; }
        value = value.replace('T', ' ');
        return /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(value) ? value + ':00' : value;
    };

    var run = function () {
        var form = filtersForm();
        if (!form) { return; }
        var values = JSON.parse(form.getAttribute('data-values') || '{}');
        var layout = JSON.parse(form.getAttribute('data-layout') || '[]');
        each(form.querySelectorAll('select[name]'), function (select) { values[select.name] = select.value; });
        var start = form.querySelector('[data-rpos-start]');
        var end = form.querySelector('[data-rpos-end]');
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
    var waiting = [];
    // back to this page from the next one (the browser's page cache): it is not loading any more
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        document.body.classList.remove('rpos-report-loading');
        waiting.forEach(function (stop) { stop(); });
        waiting = [];
    });

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target || !target.closest || !target.closest('[data-rpos-report-filters]')) { return; }
        if (target.matches('select[name]') || target.matches('[data-rpos-start]')) { run(); }
    });

    // ---------------------------------------------------------------- the table's box
    var tables = function () { return document.querySelectorAll('[data-rpos-report-table]'); };

    var fit = function () {
        each(tables(), function (table) {
            var body = table.querySelector('[data-rpos-report-scroll]');
            if (!body) { return; }
            var summary = $('report_summary');
            var total = reportHeight(table.querySelector('.fixed-table-toolbar') || table, summary, 360);
            if (total === null) {
                table.classList.remove('rpos-report-fixed');
                body.style.height = '';
                return;
            }
            var toolbar = table.querySelector('.fixed-table-toolbar');
            var pagination = table.querySelector('.fixed-table-pagination');
            var height = total - (toolbar ? toolbar.offsetHeight : 0) - (pagination ? pagination.offsetHeight : 0);
            table.classList.add('rpos-report-fixed');
            body.style.height = Math.max(120, height) + 'px';
        });
        sticky.rebuild();
    };

    // ---------------------------------------------------------------- the head under the menu while the page scrolls
    var sticky = (function () {
        var frame = null;
        var holderOf = function (table) {
            var holder = table.querySelector('.rpos-report-sticky');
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
                var grid = table.querySelector('[data-rpos-report-grid]');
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
                var grid = table.querySelector('[data-rpos-report-grid]');
                var holder = table.querySelector('.rpos-report-sticky');
                var scroller = table.querySelector('[data-rpos-report-scroll]');
                var copy = holder && holder.firstChild;
                if (!grid || !copy || !scroller) { return; }
                var top = window.radiance_sticky_offset ? window.radiance_sticky_offset() : 0;
                var head = grid.tHead.getBoundingClientRect();
                var box = scroller.getBoundingClientRect();
                var show = head.top < top && box.bottom > top + head.height * 2;
                holder.classList.toggle('is-shown', show);
                if (!show) { return; }
                holder.style.top = top + 'px';
                holder.style.left = box.left + 'px';
                holder.style.width = box.width + 'px';
                copy.style.width = grid.offsetWidth + 'px';
                copy.style.transform = 'translateX(' + (-scroller.scrollLeft) + 'px)';
                var from = grid.tHead.rows[0].cells;
                var to = copy.tHead.rows[0].cells;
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
            if (event.target && event.target.matches && event.target.matches('[data-rpos-report-scroll]')) { schedule(); }
        }, { passive: true, capture: true });
        return { rebuild: rebuild, schedule: schedule };
    })();

    // ---------------------------------------------------------------- a row's lines
    document.addEventListener('click', function (event) {
        var icon = event.target && event.target.closest ? event.target.closest('[data-rpos-report-detail]') : null;
        if (!icon) { return; }
        event.preventDefault();
        var detail = $(icon.getAttribute('aria-controls'));
        if (!detail) { return; }
        var open = detail.hidden;
        detail.hidden = !open;
        icon.setAttribute('aria-expanded', open ? 'true' : 'false');
        var glyph = icon.querySelector('.glyphicon');
        if (glyph) { glyph.className = 'glyphicon ' + (open ? 'glyphicon-minus icon-minus' : 'glyphicon-plus icon-plus'); }
        sticky.schedule();
    });

    // the lines' own sort (bootstrap-table in the detail view: a click sorts ascending, the next one descending)
    var sortLines = function (head) {
        var th = head.closest('th');
        var table = head.closest('table');
        if (!th || !table || !table.tBodies[0]) { return; }
        var index = Array.prototype.indexOf.call(th.parentNode.cells, th);
        var asc = !head.classList.contains('asc');
        each(table.tHead.querySelectorAll('.th-inner'), function (h) { h.classList.remove('asc', 'desc'); h.classList.add('both'); });
        head.classList.remove('both');
        head.classList.add(asc ? 'asc' : 'desc');
        var numeric = th.hasAttribute('data-numeric');
        var rows = Array.prototype.slice.call(table.tBodies[0].rows).filter(function (r) { return !r.classList.contains('no-records-found'); });
        rows.forEach(function (r, i) { r._order = i; });
        rows.sort(function (a, b) {
            var x = a.cells[index] ? a.cells[index].getAttribute('data-sort') || '' : '';
            var y = b.cells[index] ? b.cells[index].getAttribute('data-sort') || '' : '';
            var c = numeric ? (parseFloat(x) || 0) - (parseFloat(y) || 0) : x.localeCompare(y);
            return (asc ? c : -c) || (a._order - b._order);
        });
        rows.forEach(function (r) { table.tBodies[0].appendChild(r); });
    };
    document.addEventListener('click', function (event) {
        var head = event.target && event.target.closest ? event.target.closest('[data-rpos-report-lines] thead .th-inner.sortable') : null;
        if (head) { sortLines(head); }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') { return; }
        var head = event.target && event.target.closest ? event.target.closest('[data-rpos-report-lines] thead .th-inner.sortable') : null;
        if (head) { event.preventDefault(); sortLines(head); }
    });

    // ---------------------------------------------------------------- print, refresh
    var queryOf = function (table) { return table ? table.querySelector('[data-rpos-table-form]') : null; };

    var visibleColumns = function (table) {
        var fields = [];
        each(table.querySelectorAll('.columns .keep-open input[data-field]'), function (box) {
            if (box.checked) { fields.push(box.getAttribute('data-field')); }
        });
        return fields;
    };

    document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('[data-rpos-report-print]') : null;
        if (!link) { return; }
        event.preventDefault();
        var table = link.closest('[data-rpos-report-table]') || document.querySelector('[data-rpos-report-table]');
        var form = queryOf(table);
        if (!form) { window.print(); return; }
        var params = new URLSearchParams(new FormData(form));
        params.set('columns', visibleColumns(table).join(','));
        var open = link.closest('.open');
        if (open) { open.classList.remove('open'); }
        window.open(link.getAttribute('data-rpos-report-print').replace(/\/export\/pdf$/, '/printable') + '?' + params.toString(), '_blank');
    });

    var refresh = function () {
        each(tables(), function (table) {
            var form = queryOf(table);
            var body = table.querySelector('.rpos-table-body');
            if (!form || !body || !window.htmx) { return; }
            var values = {};
            new FormData(form).forEach(function (v, k) { values[k] = v; });
            values.refresh = '1';
            htmx.ajax('GET', form.getAttribute('action'), { target: '#' + body.id, swap: 'outerHTML', values: values });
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
        if (event.target && event.target.closest && event.target.closest('[data-rpos-report-table]')) { fit(); }
    });

    // ---------------------------------------------------------------- charts (views/reports/graphs/*.php)
    var chartBox = function () { return $('chart1'); };

    // manage_tables.js: a chart with many points scrolls inside its own box; each label gets room to read flat
    var chartWidth = function (count, per) {
        var box = chartBox();
        return Math.max(box ? box.clientWidth : 0, count * (per || 84)) + 'px';
    };
    var chartHeight = function (count, per) {
        var box = chartBox();
        return Math.max(box ? box.clientHeight : 0, count * (per || 34)) + 'px';
    };
    window.radiance_chart_width = chartWidth;
    window.radiance_chart_height = chartHeight;

    var fitChart = function () {
        var box = chartBox();
        if (!box) { return; }
        box.style.height = (reportHeight(box, $('chart_report_summary'), 280) || 320) + 'px';
    };

    var drawChart = function () {
        var box = chartBox();
        var source = $('rpos-report-chart');
        if (!box || !source || !window.Chartist) { return; }
        var c = JSON.parse(source.textContent || '{}');
        var money = function (value) { return c.currency ? c.symbol + value : value; };
        // Chartist writes axis labels and the tooltip plugin its text as HTML (RadOSPOS's xss_clean ran before them):
        // an item named "<img onerror=...>" must stay text. Pie slice labels are SVG text and stay as they are.
        var esc = function (text) {
            return String(text == null ? '' : text).replace(/[&<>"']/g, function (ch) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
            });
        };
        c.series = (c.series || []).map(function (point) {
            return point && typeof point === 'object' ? { meta: esc(point.meta), value: point.value } : point;
        });
        if (c.type !== 'pie') { c.labels = (c.labels || []).map(esc); }
        var titles = function () {
            return Chartist.plugins.ctAxisTitle({
                axisX: { axisTitle: c.x_title, axisClass: 'ct-axis-title', offset: { x: 0, y: 58 }, textAnchor: 'middle' },
                axisY: { axisTitle: c.y_title, axisClass: 'ct-axis-title', offset: { x: 0, y: 0 }, textAnchor: 'middle', flipTitle: false }
            });
        };
        var chart;
        if (c.type === 'line') {
            chart = new Chartist.Line('#chart1', { labels: c.labels, series: [{ name: c.y_title, data: c.series }] }, {
                width: chartWidth(c.labels.length),
                height: '100%',
                showPoint: true,
                lineSmooth: false,
                chartPadding: { top: 24, right: 24, bottom: 28 },
                axisX: { offset: 36, position: 'end', labelOffset: { x: 0, y: 6 } },
                axisY: { offset: 80, labelOffset: { x: -20, y: 0 }, labelInterpolationFnc: money },
                plugins: [
                    titles(),
                    Chartist.plugins.ctPointLabels({ textAnchor: 'middle', labelInterpolationFnc: money }),
                    Chartist.plugins.tooltip({ pointClass: 'ct-tooltip-point', transformTooltipTextFnc: money })
                ]
            }, [['screen and (min-width: 640px)', { height: '100%' }]]);
            chart.on('draw', function (data) {
                if (data.type === 'point') {
                    data.element.replace(new Chartist.Svg('circle', { cx: [data.x], cy: [data.y], r: [5], 'ct:value': data.value.y, 'ct:meta': data.meta, 'class': 'ct-tooltip-point' }, 'ct-area'));
                }
            });
        } else if (c.type === 'bar') {
            new Chartist.Bar('#chart1', { labels: c.labels, series: [{ name: c.y_title, data: c.series }] }, {
                width: chartWidth(c.labels.length),
                height: '100%',
                chartPadding: { top: 24, right: 24, bottom: 28 },
                axisX: { offset: 36, position: 'end' },
                axisY: { offset: 60, labelInterpolationFnc: money },
                plugins: [titles(), Chartist.plugins.ctBarLabels(), Chartist.plugins.ctPointLabels({ textAnchor: 'middle' })]
            }, [['screen and (min-width: 640px)', { height: '100%' }]]);
        } else if (c.type === 'hbar') {
            new Chartist.Bar('#chart1', { labels: c.labels, series: [{ name: c.y_title, data: c.series }] }, {
                width: '100%',
                height: chartHeight(c.labels.length),
                chartPadding: { top: 24, right: 32, bottom: 28 },
                horizontalBars: true,
                axisX: { offset: 36, position: 'end', labelInterpolationFnc: money },
                axisY: { offset: 120 },
                plugins: [titles(), Chartist.plugins.ctBarLabels(), Chartist.plugins.ctPointLabels({ textAnchor: 'middle' })]
            }, [['screen and (min-width: 640px)', { height: chartHeight(c.labels.length) }]]);
        } else {
            chart = new Chartist.Pie('#chart1', { labels: c.labels, series: c.series }, {
                width: '100%',
                height: '100%',
                chartPadding: { top: 20, bottom: 100 },
                labelPosition: 'outside',
                labelDirection: 'explode',
                plugins: [Chartist.plugins.tooltip({ transformTooltipTextFnc: money })]
            }, [['screen and (min-width: 640px)', { height: '100%', chartPadding: { top: 20, bottom: 20 } }]]);
            // RadOSPOS: a random colour per slice (Chartist has 15)
            chart.on('draw', function (data) {
                if (data.type === 'slice') {
                    var r = Math.floor(Math.random() * 256), g = Math.floor(Math.random() * 256), b = Math.floor(Math.random() * 256);
                    data.element.attr({ style: 'fill: #' + ((1 << 24) + (r << 16) + (g << 8) + b).toString(16).slice(1) });
                }
            });
        }
    };

    var init = function () {
        fit();
        if (chartBox()) {
            fitChart();
            try { drawChart(); } finally {
                // its skeleton (Report_page::chart_skeleton) goes; it shows again while other filters load
                chartBox().classList.add('is-drawn');
            }
        }
    };
    window.addEventListener('resize', function () { fit(); fitChart(); });
    if (PHONE.addEventListener) { PHONE.addEventListener('change', fit); }
    window.addEventListener('load', fit);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
