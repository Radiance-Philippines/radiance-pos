/*
 * The office screens (modules/giftcards, expenses, expenses_categories, cashups): their browser part, without jQuery.
 * - Print (printdoc()): the list on paper.
 * - The look-up boxes (a gift card's Customer, an expense's Supplier): HTMX fetches the suggestions as you type
 *   (300 ms); a pick puts the label in the box and the id in the hidden field; an emptied box clears it; arrows + Enter
 *   pick, Esc closes the list. The Supplier box: "Start Typing Supplier's name..." until a supplier is chosen; a
 *   chosen supplier is read-only, the red X removes it.
 * - Dates: the calendar beside a date (and a click on a read-only date) opens the browser's date and time picker; the
 *   pick is written in the shop's own format (dateformat + timeformat, PHP date() letters).
 * - The cash-up Total: worked out on the server (cashups/ajax_cashup_total) as an amount is typed;
 *   on the close form also "Check the drawer" (#94): what the drawer should hold, SHORT / OVER, the count by denomination.
 * The shared list (rpos-table.js) and dialog (rpos-dialog.js) do the rest. ES2015, no :has() (Chrome 99 cashier PCs).
 */
(function () {
    'use strict';

    /** cashups/ajax_cashup_total's answer: the Total; on the close form (#94) also "Check the drawer" */
    interface CashupTotal {
        total: string;
        figures?: string;
        /** each denomination's line, by its value */
        lines?: Record<string, string>;
        count_total?: string;
        locked?: boolean;
        /** the count's sum while it is locked */
        counted?: string | null;
    }
    /** cashups/closing_figures's answer (#110), {} when there is no shift to close */
    interface ClosingFigures {
        figures?: string;
        lines?: Record<string, string>;
        count_total?: string;
        locked?: boolean;
        counted?: string | null;
        /** #212: the wallets step's SHORT / OVER */
        wallets?: string;
        state?: 'pending' | 'short' | 'over' | 'even';
    }

    var byId = function <T extends HTMLElement = HTMLElement>(id: string) { return document.getElementById(id) as T | null; };
    var csrf = function () {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content')! : '';
    };

    // ---------------------------------------------------------------- Print
    document.addEventListener('click', function (event) {
        if ((event.target as Element).closest && (event.target as Element).closest('[data-rpos-office-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    // ---------------------------------------------------------------- look-up boxes
    var listOf = function (input: HTMLInputElement | null) { return input ? document.querySelector('.rpos-office-suggest[data-for="' + input.id + '"]') : null; };
    var options = function (list: Element | null): Element[] { return list ? Array.prototype.slice.call(list.querySelectorAll('.ui-menu-item')) : []; };
    var hintOf = function (input: Element) { return input.getAttribute('data-rpos-office-hint') || ''; };
    var closeList = function (list: Element | null) {
        if (!list) { return; }
        list.innerHTML = '';
        var input = byId(list.getAttribute('data-for')!);
        if (input) { input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    };
    var removeButtonFor = function (input: HTMLInputElement) { return input && input.id === 'supplier_name' ? byId('remove_supplier_button') : null; };
    var pick = function (input: HTMLInputElement, option: Element) {
        var hidden = byId<HTMLInputElement>(input.getAttribute('data-rpos-office-pick')!);
        input.value = option.getAttribute('data-label')!;
        if (hidden) { hidden.value = option.getAttribute('data-value')!; }
        closeList(listOf(input));
        var remove = removeButtonFor(input);
        if (remove) {
            // a chosen supplier is read-only until the red X removes it
            input.setAttribute('readonly', 'readonly');
            remove.style.display = 'inline-block';
        }
    };

    document.addEventListener('input', function (event) {
        var input = event.target as HTMLInputElement;
        if (!input.matches || !input.matches('[data-rpos-office-pick]')) { return; }
        if (input.value.trim() === '') {
            var hidden = byId<HTMLInputElement>(input.getAttribute('data-rpos-office-pick')!);
            if (hidden) { hidden.value = ''; }
            closeList(listOf(input));
        }
    });

    // the Supplier box's hint: gone while you type, back when the box is left empty
    document.addEventListener('focusin', function (event) {
        var input = event.target as HTMLInputElement;
        if (input.matches && input.matches('[data-rpos-office-hint]') && !input.readOnly && input.value === hintOf(input)) {
            input.value = '';
        }
    });
    document.addEventListener('focusout', function (event) {
        var input = event.target as HTMLInputElement;
        if (input.matches && input.matches('[data-rpos-office-hint]') && !input.readOnly && input.value.trim() === '') {
            input.value = hintOf(input);
        }
    });

    document.addEventListener('click', function (event) {
        var remove = (event.target as Element).closest ? (event.target as Element).closest<HTMLElement>('#remove_supplier_button') : null;
        if (!remove) { return; }
        event.preventDefault();
        var input = byId<HTMLInputElement>('supplier_name');
        var hidden = byId<HTMLInputElement>('supplier_id');
        if (hidden) { hidden.value = ''; }
        if (input) {
            input.removeAttribute('readonly');
            input.value = '';
            input.focus();
        }
        remove.style.display = 'none';
    });

    document.addEventListener('keydown', function (event) {
        var input = event.target as HTMLInputElement;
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
        if ((event.target as Element).closest && (event.target as Element).closest('.rpos-office-suggest .ui-menu-item')) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('.rpos-office-suggest .ui-menu-item') : null;
        if (option) {
            var list = option.closest('.rpos-office-suggest');
            var input = list ? byId<HTMLInputElement>(list.getAttribute('data-for')!) : null;
            if (input) { pick(input, option); }
            return;
        }
        Array.prototype.forEach.call(document.querySelectorAll('.rpos-office-suggest'), function (list: Element) {
            if (!list.contains(event.target as Node)) { closeList(list); }
        });
    });

    // a late answer for a box that was emptied, left or made read-only is dropped
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.classList || !target.classList.contains('rpos-office-suggest')) { return; }
        var input = byId<HTMLInputElement>(target.getAttribute('data-for')!);
        if (!input || input.readOnly || input.value.trim() === '' || document.activeElement !== input) { event.detail.shouldSwap = false; }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.classList || !target.classList.contains('rpos-office-suggest')) { return; }
        var input = byId(target.getAttribute('data-for')!);
        if (input) { input.setAttribute('aria-expanded', options(target).length ? 'true' : 'false'); }
    });

    // ---------------------------------------------------------------- dates in the shop's format
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var pad = function (n: number) { return (n < 10 ? '0' : '') + n; };

    /** PHP date($format) for a Date (the letters the shop's formats use) */
    var formatDate = function (format: string, d: Date) {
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

    var isoOf = function (d: Date) {
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    };

    var openPicker = function (field: HTMLInputElement | null) {
        if (!field) { return; }
        // a picker closed without a pick leaves its input behind: one at a time
        Array.prototype.forEach.call(document.querySelectorAll('.rpos-office-native-date'), function (old: Element) { old.parentNode!.removeChild(old); });
        var native = document.createElement('input');
        native.type = 'datetime-local';
        native.step = '1';
        native.className = 'rpos-office-native-date';
        native.tabIndex = -1;
        native.setAttribute('aria-hidden', 'true');
        native.value = field.getAttribute('data-iso') || '';
        // inside the field's own group: the dialog is modal, so anything outside it could not open a picker
        var host = field.parentNode!;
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
        var addon = (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-office-datepick]') : null;
        if (addon) {
            event.preventDefault();
            openPicker(byId<HTMLInputElement>(addon.getAttribute('data-rpos-office-datepick')!));
            return;
        }
        var field = (event.target as Element).closest ? (event.target as Element).closest<HTMLInputElement>('input[data-rpos-office-datetime][readonly]') : null;
        if (field) { openPicker(field); }
    });

    // ---------------------------------------------------------------- the cash-up Total
    // On the close form (#94, rpos_reconcile) the answer also redraws "Check the drawer": the figures (what the drawer
    // should hold, SHORT / OVER), each denomination's line and the count's sum; while a count by denomination is
    // typed, Closed Cash is its sum (read-only), and becomes typeable again when the count is emptied. Every amount is
    // worked out on the server, in the shop's number format; nothing here adds money up.
    // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
    var timer: number | null = null;
    var seq = 0;
    var recalc = function (form: HTMLFormElement) {
        clearTimeout(timer!);
        timer = setTimeout(function () {
            var body = new URLSearchParams();
            var reconcile = !!form.querySelector('[name="rpos_reconcile"]');
            if (reconcile) {
                // each control as an input: a select or a textarea has the name, disabled, type and value read too
                Array.prototype.forEach.call(form.elements, function (field: HTMLInputElement) {
                    if (!field.name || field.disabled || field.name === 'csrf_token' || field.name === 'rpos_action') { return; }
                    if ((field.type === 'checkbox' || field.type === 'radio') && !field.checked) { return; }
                    body.append(field.name, field.value);
                });
            } else {
                ['open_amount_cash', 'transfer_amount_cash', 'closed_amount_due', 'closed_amount_cash', 'closed_amount_card', 'closed_amount_check'].forEach(function (name) {
                    var field = form.querySelector<HTMLInputElement>('[name="' + name + '"]');
                    body.append(name, field ? field.value : '');
                });
            }
            // the Total is worked out on the server: a bar in its place until it comes (public/js/rpos-motion.js)
            var total = form.querySelector<HTMLInputElement>('[name="closed_amount_total"]');
            var stop = window.rposMotion && total ? window.rposMotion.pending(total, 'rpos-pending-field') : function () {};
            var mine = ++seq;
            fetch(form.getAttribute('data-rpos-office-cashup')!, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            }).then(function (response): Promise<CashupTotal> | null {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                stop();
                // an answer overtaken by a newer one is dropped (typing fast)
                if (!data || mine !== seq || !form.isConnected) { return; }
                if (total && typeof data.total === 'string') { total.value = data.total; }
                if (typeof data.figures === 'string') {
                    var figures = form.querySelector('[data-rpos-cashup-figures]');
                    if (figures) { figures.outerHTML = data.figures; }
                }
                if (data.lines) {
                    Object.keys(data.lines).forEach(function (value) {
                        var cell = form.querySelector('[data-rpos-cashup-line="' + value + '"]');
                        if (cell) { cell.textContent = data.lines![value]; }
                    });
                }
                var sum = form.querySelector('[data-rpos-cashup-count-total]');
                if (sum && typeof data.count_total === 'string') { sum.textContent = data.count_total; }
                var counted = form.querySelector<HTMLInputElement>('[data-rpos-cashup-counted]');
                var note = form.querySelector<HTMLElement>('[data-rpos-cashup-locked-note]');
                if (counted && typeof data.locked === 'boolean') {
                    if (data.locked) {
                        counted.value = data.counted || '';
                        counted.setAttribute('readonly', 'readonly');
                    } else {
                        counted.removeAttribute('readonly');
                    }
                    if (note) { note.hidden = !data.locked; }
                }
            }).catch(function () { stop(); /* the Total is worked out again on Submit */ });
        }, 150);
    };
    // a close sent back with something to fix (#94: the count, a remark for a drawer short or over): its first field
    // comes into view, as the list of what to fix sits at the top, out of sight below the figures
    document.addEventListener('htmx:afterSettle', function () {
        // the form in the dialog now (an outerHTML swap leaves the event's target detached)
        setTimeout(function () {
            var wrap = document.getElementById('cashups_form_wrap') || document.getElementById('cashups_closing_wrap') || document.getElementById('cashups_opening_wrap');
            var first = wrap ? wrap.querySelector('.rpos-cashup-field-error') : null;
            if (!first) { return; }
            var group = first.closest('.form-group, .rpos-cashup-remark') || first.previousElementSibling || first;
            var field = group.querySelector<HTMLInputElement | HTMLTextAreaElement>('textarea, input:not([type=hidden]):not([readonly])');
            group.scrollIntoView({ block: 'center' });
            if (field) { field.focus({ preventScroll: true }); }
        }, 0);
    });
    var watched = '[data-rpos-office-cashup-amount], [data-rpos-cashup-denomination], form[data-rpos-office-cashup] input[data-rpos-office-datetime]';
    ['input', 'change'].forEach(function (type) {
        document.addEventListener(type, function (event) {
            var input = event.target as Element;
            if (!input.matches || !input.matches(watched)) { return; }
            // a typed amount waits for typing (input); a date picked from the calendar comes as a change
            if (type === 'change' && !input.matches('input[data-rpos-office-datetime]')) { return; }
            var form = input.closest<HTMLFormElement>('form[data-rpos-office-cashup]');
            if (form) { recalc(form); }
        });
    });

    // ---------------------------------------------------------------- a shift's closing (#110)
    // As the total or the count by bill and coin is typed: the figures (what the drawer should hold, SHORT / OVER) come
    // back from the server (cashups/closing_figures), the count's lines and sum with them; while a count by bill and
    // coin is typed the total is its sum (read-only); the remark shows only while the drawer (or GCash, #166) is short or over.
    var closeTimer: number | null = null;
    var closeSeq = 0;
    var reclose = function (form: HTMLFormElement) {
        clearTimeout(closeTimer!);
        closeTimer = setTimeout(function () {
            var body = new URLSearchParams();
            Array.prototype.forEach.call(form.elements, function (field: HTMLInputElement) {
                if (!field.name || field.disabled || field.name === 'csrf_token' || field.name === 'rpos_action' || field.name === 'remark') { return; }
                body.append(field.name, field.value);
            });
            var mine = ++closeSeq;
            fetch(form.getAttribute('data-rpos-cashup-close')!, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrf(), 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            }).then(function (response): Promise<ClosingFigures> | null {
                return response.ok ? response.json() : null;
            }).then(function (data) {
                if (!data || mine !== closeSeq || !form.isConnected) { return; }
                if (typeof data.figures === 'string') {
                    var figures = form.querySelector('[data-rpos-cashup-figures]');
                    if (figures) { figures.outerHTML = data.figures; }
                }
                if (data.lines) {
                    Object.keys(data.lines).forEach(function (value) {
                        var cell = form.querySelector('[data-rpos-cashup-line="' + value + '"]');
                        if (cell) { cell.textContent = data.lines![value]; }
                    });
                }
                var sum = form.querySelector('[data-rpos-cashup-count-total]');
                if (sum && typeof data.count_total === 'string') { sum.textContent = data.count_total; }
                var total = form.querySelector<HTMLInputElement>('[data-rpos-cashup-total]');
                var note = form.querySelector<HTMLElement>('[data-rpos-cashup-locked-note]');
                if (total && typeof data.locked === 'boolean') {
                    if (data.locked) {
                        total.value = data.counted || '';
                        total.setAttribute('readonly', 'readonly');
                    } else if (total.hasAttribute('readonly')) {
                        total.removeAttribute('readonly');
                        total.value = '';
                    }
                    if (note) { note.hidden = !data.locked; }
                }
                // #212: the closing's wallets step, each wallet's SHORT / OVER as its balance is typed
                if (typeof data.wallets === 'string') {
                    var verdicts = form.querySelector('[data-rpos-ew-verdicts]');
                    if (verdicts) { verdicts.outerHTML = data.wallets; }
                }
                var remark = form.querySelector<HTMLElement>('[data-rpos-cashup-remark]');
                if (remark && typeof data.state === 'string') {
                    remark.hidden = !(data.state === 'short' || data.state === 'over') && !remark.classList.contains('has-error');
                }
            }).catch(function () { /* worked out again when the closing is verified */ });
        }, 150);
    };
    document.addEventListener('input', function (event) {
        var input = event.target as Element;
        if (!input.matches || !input.matches('[data-rpos-cashup-total], [data-rpos-cashup-denomination], [data-rpos-cashup-gcash], [data-rpos-ew-counted]')) { return; }
        var form = input.closest<HTMLFormElement>('form[data-rpos-cashup-close]');
        if (form) { reclose(form); }
    });

    // ---------------------------------------------------------------- e-wallets (#212)
    // Cash count's drawer and wallet cards: their lines open on a laptop or a tablet, one line (the amount and "Lines")
    // on a phone; drawn again after each opening, closing or cash-in (HTMX)
    var openLines = function (root: Document | Element) {
        if (!window.matchMedia('(min-width: 768px)').matches) { return; }
        Array.prototype.forEach.call((root || document).querySelectorAll('details[data-rpos-ew-lines]'), function (d: HTMLDetailsElement) { d.open = true; });
    };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { openLines(document); }); } else { openLines(document); }
    document.addEventListener('htmx:load', function (event) { openLines(event.detail && event.detail.elt); });
    // the expense form's "Paid from wallet" follows its payment type: the wallet of that type (the expense's branch's
    // first), or "Not a shop wallet" for any other type
    document.addEventListener('change', function (event) {
        var t = event.target as HTMLSelectElement | null;
        if (!t || t.id !== 'payment_type' || !t.form) { return; }
        var pick = t.form.querySelector<HTMLSelectElement>('[data-rpos-ew-expense-wallet]');
        if (!pick) { return; }
        var branch = t.form.querySelector<HTMLSelectElement>('#location_id');
        var at = branch ? branch.value : '';
        var first = '';
        var mine = '';
        Array.prototype.forEach.call(pick.options, function (o: HTMLOptionElement) {
            if (o.value === '' || o.getAttribute('data-type') !== t!.value) { return; }
            if (first === '') { first = o.value; }
            if (mine === '' && o.getAttribute('data-branch') === at) { mine = o.value; }
        });
        pick.value = mine || first;
    });
})();
