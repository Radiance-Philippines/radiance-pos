/*
 * The office screens (modules/giftcards, expenses, expenses_categories, cashups): what RadOSPOS's views/giftcards,
 * expenses and cashups did with jQuery UI, bootstrap-datetimepicker and inline scripts.
 * - Print (printdoc()): the list on paper.
 * - The look-up boxes (a gift card's Customer, an expense's Supplier): HTMX fetches the suggestions as you type
 *   (300 ms); a pick puts the label in the box and the id in the hidden field; an emptied box clears it; arrows + Enter
 *   pick, Esc closes the list. The Supplier box: "Start Typing Supplier's name..." until a supplier is chosen; a
 *   chosen supplier is read-only, the red X removes it.
 * - Dates: the calendar beside a date (and a click on a read-only date) opens the browser's date and time picker; the
 *   pick is written in the shop's own format (dateformat + timeformat, PHP date() letters).
 * - The cash-up Total: worked out on the server (cashups/ajax_cashup_total) as an amount is typed, as RadOSPOS did.
 * The shared list (rpos-table.js) and dialog (rpos-dialog.js) do the rest. ES2015, no :has() (Chrome 99 cashier PCs).
 */
(function () {
    'use strict';

    var byId = function (id) { return document.getElementById(id); };
    var csrf = function () {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    };

    // ---------------------------------------------------------------- Print
    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('[data-rpos-office-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    // ---------------------------------------------------------------- look-up boxes
    var listOf = function (input) { return input ? document.querySelector('.rpos-office-suggest[data-for="' + input.id + '"]') : null; };
    var options = function (list) { return list ? Array.prototype.slice.call(list.querySelectorAll('.ui-menu-item')) : []; };
    var hintOf = function (input) { return input.getAttribute('data-rpos-office-hint') || ''; };
    var closeList = function (list) {
        if (!list) { return; }
        list.innerHTML = '';
        var input = byId(list.getAttribute('data-for'));
        if (input) { input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    };
    var removeButtonFor = function (input) { return input && input.id === 'supplier_name' ? byId('remove_supplier_button') : null; };
    var pick = function (input, option) {
        var hidden = byId(input.getAttribute('data-rpos-office-pick'));
        input.value = option.getAttribute('data-label');
        if (hidden) { hidden.value = option.getAttribute('data-value'); }
        closeList(listOf(input));
        var remove = removeButtonFor(input);
        if (remove) {
            // RadOSPOS: a chosen supplier is read-only until the red X removes it
            input.setAttribute('readonly', 'readonly');
            remove.style.display = 'inline-block';
        }
    };

    document.addEventListener('input', function (event) {
        var input = event.target;
        if (!input.matches || !input.matches('[data-rpos-office-pick]')) { return; }
        if (input.value.trim() === '') {
            var hidden = byId(input.getAttribute('data-rpos-office-pick'));
            if (hidden) { hidden.value = ''; }
            closeList(listOf(input));
        }
    });

    // the Supplier box's hint: gone while you type, back when the box is left empty
    document.addEventListener('focusin', function (event) {
        var input = event.target;
        if (input.matches && input.matches('[data-rpos-office-hint]') && !input.readOnly && input.value === hintOf(input)) {
            input.value = '';
        }
    });
    document.addEventListener('focusout', function (event) {
        var input = event.target;
        if (input.matches && input.matches('[data-rpos-office-hint]') && !input.readOnly && input.value.trim() === '') {
            input.value = hintOf(input);
        }
    });

    document.addEventListener('click', function (event) {
        var remove = event.target.closest ? event.target.closest('#remove_supplier_button') : null;
        if (!remove) { return; }
        event.preventDefault();
        var input = byId('supplier_name');
        var hidden = byId('supplier_id');
        if (hidden) { hidden.value = ''; }
        if (input) {
            input.removeAttribute('readonly');
            input.value = '';
            input.focus();
        }
        remove.style.display = 'none';
    });

    document.addEventListener('keydown', function (event) {
        var input = event.target;
        if (!input.matches || !input.matches('[data-rpos-office-pick]')) { return; }
        var list = listOf(input);
        var all = options(list);
        if (all.length === 0) { return; }
        var current = -1;
        all.forEach(function (o, i) { if (o.getAttribute('aria-selected') === 'true') { current = i; } });
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            var next = current === -1 ? (event.key === 'ArrowDown' ? 0 : all.length - 1) : (current + (event.key === 'ArrowDown' ? 1 : -1) + all.length) % all.length;
            all.forEach(function (o, i) { o.setAttribute('aria-selected', i === next ? 'true' : 'false'); });
            input.setAttribute('aria-activedescendant', all[next].id);
        } else if (event.key === 'Enter') {
            // Enter picks (the dialog's Enter = Submit waits until the list is closed)
            event.preventDefault();
            event.stopImmediatePropagation();
            pick(input, all[current === -1 ? 0 : current]);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeList(list);
        }
    }, true);

    document.addEventListener('mousedown', function (event) {
        if (event.target.closest && event.target.closest('.rpos-office-suggest .ui-menu-item')) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = event.target.closest ? event.target.closest('.rpos-office-suggest .ui-menu-item') : null;
        if (option) {
            var list = option.closest('.rpos-office-suggest');
            var input = list ? byId(list.getAttribute('data-for')) : null;
            if (input) { pick(input, option); }
            return;
        }
        Array.prototype.forEach.call(document.querySelectorAll('.rpos-office-suggest'), function (list) {
            if (!list.contains(event.target)) { closeList(list); }
        });
    });

    // a late answer for a box that was emptied, left or made read-only is dropped
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.classList || !target.classList.contains('rpos-office-suggest')) { return; }
        var input = byId(target.getAttribute('data-for'));
        if (!input || input.readOnly || input.value.trim() === '' || document.activeElement !== input) { event.detail.shouldSwap = false; }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.classList || !target.classList.contains('rpos-office-suggest')) { return; }
        var input = byId(target.getAttribute('data-for'));
        if (input) { input.setAttribute('aria-expanded', options(target).length ? 'true' : 'false'); }
    });

    // ---------------------------------------------------------------- dates in the shop's format
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };

    /** PHP date($format) for a Date (the letters OSPOS's formats use) */
    var formatDate = function (format, d) {
        var h = d.getHours();
        var out = '';
        for (var i = 0; i < format.length; i++) {
            var c = format.charAt(i);
            switch (c) {
                case 'd': out += pad(d.getDate()); break;
                case 'j': out += d.getDate(); break;
                case 'm': out += pad(d.getMonth() + 1); break;
                case 'n': out += d.getMonth() + 1; break;
                case 'Y': out += d.getFullYear(); break;
                case 'y': out += pad(d.getFullYear() % 100); break;
                case 'M': out += MONTHS[d.getMonth()].slice(0, 3); break;
                case 'F': out += MONTHS[d.getMonth()]; break;
                case 'D': out += DAYS[d.getDay()].slice(0, 3); break;
                case 'l': out += DAYS[d.getDay()]; break;
                case 'H': out += pad(h); break;
                case 'G': out += h; break;
                case 'h': out += pad(h % 12 === 0 ? 12 : h % 12); break;
                case 'g': out += (h % 12 === 0 ? 12 : h % 12); break;
                case 'i': out += pad(d.getMinutes()); break;
                case 's': out += pad(d.getSeconds()); break;
                case 'A': out += h < 12 ? 'AM' : 'PM'; break;
                case 'a': out += h < 12 ? 'am' : 'pm'; break;
                case '\\': i++; out += format.charAt(i); break;
                default: out += c;
            }
        }
        return out;
    };

    var isoOf = function (d) {
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    };

    var openPicker = function (field) {
        if (!field) { return; }
        // a picker closed without a pick leaves its input behind: one at a time
        Array.prototype.forEach.call(document.querySelectorAll('.rpos-office-native-date'), function (old) { old.parentNode.removeChild(old); });
        var native = document.createElement('input');
        native.type = 'datetime-local';
        native.step = '1';
        native.className = 'rpos-office-native-date';
        native.tabIndex = -1;
        native.setAttribute('aria-hidden', 'true');
        native.value = field.getAttribute('data-iso') || '';
        // inside the field's own group: the dialog is modal, so anything outside it could not open a picker
        var host = field.parentNode;
        native.style.left = field.offsetLeft + 'px';
        native.style.top = (field.offsetTop + field.offsetHeight) + 'px';
        host.appendChild(native);
        var done = function () { if (native.parentNode) { native.parentNode.removeChild(native); } };
        native.addEventListener('change', function () {
            if (native.value) {
                var parts = native.value.split(/[-T:]/).map(function (p) { return parseInt(p, 10); });
                var d = new Date(parts[0], parts[1] - 1, parts[2], parts[3] || 0, parts[4] || 0, parts[5] || 0);
                field.value = formatDate(field.getAttribute('data-rpos-office-datetime') || 'm/d/Y h:i:s A', d);
                field.setAttribute('data-iso', isoOf(d));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            }
            done();
        });
        native.addEventListener('blur', function () { setTimeout(done, 0); });
        if (typeof native.showPicker === 'function') {
            try {
                native.showPicker();
                return;
            } catch (e) { /* no picker here: the field takes typing instead */ }
        }
        done();
        field.removeAttribute('readonly');
        field.focus();
    };

    document.addEventListener('click', function (event) {
        var addon = event.target.closest ? event.target.closest('[data-rpos-office-datepick]') : null;
        if (addon) {
            event.preventDefault();
            openPicker(byId(addon.getAttribute('data-rpos-office-datepick')));
            return;
        }
        var field = event.target.closest ? event.target.closest('input[data-rpos-office-datetime][readonly]') : null;
        if (field) { openPicker(field); }
    });

    // ---------------------------------------------------------------- the cash-up Total
    var timer = null;
    document.addEventListener('input', function (event) {
        var input = event.target;
        if (!input.matches || !input.matches('[data-rpos-office-cashup-amount]')) { return; }
        var form = input.closest('form[data-rpos-office-cashup]');
        if (!form) { return; }
        clearTimeout(timer);
        timer = setTimeout(function () {
            var body = new URLSearchParams();
            ['open_amount_cash', 'transfer_amount_cash', 'closed_amount_due', 'closed_amount_cash', 'closed_amount_card', 'closed_amount_check'].forEach(function (name) {
                var field = form.querySelector('[name="' + name + '"]');
                body.append(name, field ? field.value : '');
            });
            // the Total is worked out on the server: a bar in its place until it comes (public/js/rpos-motion.js)
            var total = form.querySelector('[name="closed_amount_total"]');
            var stop = window.rposMotion && total ? window.rposMotion.pending(total, 'rpos-pending-field') : function () {};
            fetch(form.getAttribute('data-rpos-office-cashup'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                stop();
                if (data && total && typeof data.total === 'string') { total.value = data.total; }
            }).catch(function () { stop(); /* the Total is worked out again on Submit */ });
        }, 150);
    });
})();
