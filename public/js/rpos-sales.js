/*
 * The cashier's page behaviour (RadOSPOS register.php's inline jQuery, without jQuery): the item / customer /
 * gift card suggestions (HTMX fetches them, 300 ms after typing; arrows + Enter pick one, a scan's Enter adds the
 * item), the payment type switch (check_payment_type), the Alt+1..9 / Esc shortcuts, the new customer / item going
 * into the sale once its form in the slide-over (public/js/rpos-dialog.js: Suspended, Shortcuts, New Customer, New
 * Item) is saved, and the receipt's print. HTMX redraws #rpos-register after every action; this file only listens
 * on document, so it keeps working across the swaps.
 */
(function () {
    'use strict';

    var $ = function (id) { return document.getElementById(id); };
    var finePointer = window.matchMedia && window.matchMedia('(pointer: fine)').matches;
    var completeAfterPayment = false;

    // ---------------------------------------------------------------- the register after every draw

    var paymentState = function () {
        var box = $('payment_details');
        if (!box || !box.dataset.payment) { return null; }
        try { return JSON.parse(box.dataset.payment); } catch (e) { return null; }
    };

    // RadOSPOS check_payment_type(): the total, the change and the tendered box follow the payment type
    var checkPaymentType = function () {
        var state = paymentState();
        var select = $('payment_types');
        var input = $('amount_tendered');
        if (!state || !select || !input) { return; }
        var label = $('amount_tendered_label');
        var total = $('sale_total');
        var due = $('sale_amount_due');
        var type = select.value;
        if (type === state.giftcard) {
            if (total) { total.textContent = state.total; }
            if (due) { due.textContent = state.amount_due; }
            if (label) { label.textContent = state.label_giftcard; }
            input.dataset.giftcard = '1';
            input.setAttribute('inputmode', 'text');
            if (!input.disabled) { input.value = ''; input.focus(); }
        } else {
            var cash = type === state.cash && state.cash_mode === '1';
            if (total) { total.textContent = state.non_cash_total; }
            if (due) { due.textContent = cash ? state.cash_amount_due : state.amount_due; }
            if (label) { label.textContent = state.label_tendered; }
            input.dataset.giftcard = '0';
            input.setAttribute('inputmode', state.signed_inputmode || 'decimal');
            if (!input.disabled) { input.value = cash ? state.tendered_cash : state.tendered; }
            closeSuggestions($('giftcard_suggestions'));
        }
    };

    // the slide-over (Suspended, Shortcuts, New Customer, New Item) is open
    var anyDialogOpen = function () {
        var slide = $('rpos-dialog');
        return !!(slide && slide.open);
    };

    // RadOSPOS register.php: $('#item').focus() on every load, whatever the screen (a touch screen too); a sale refused
    // for the special-discount buyer's missing ID number puts the cashier in that field instead (#85)
    var drawn = function () {
        checkPaymentType();
        var missing = document.querySelector('#rpos-buyer input[aria-invalid="true"]');
        if (missing && !anyDialogOpen()) {
            missing.focus();
        } else if ($('item') && !anyDialogOpen()) {
            // Tiles (#188): the box takes the focus where it is, the page stays at the tile just tapped
            $('item').focus($('item').hasAttribute('data-rpos-tiles-search') ? { preventScroll: true } : undefined);
        }
        // "Open the cash count first" (#94): the opening cash is ready to type (or to confirm with Enter)
        var opening = $('rpos-cash-open-amount');
        if (opening && !anyDialogOpen()) {
            opening.focus();
            if (opening.select) { opening.select(); }
        }
        if (completeAfterPayment) {
            completeAfterPayment = false;
            var finish = $('finish_sale_button');
            if (finish) { finish.click(); }
        }
    };

    // ---------------------------------------------------------------- the hint in the item and customer boxes

    // RadOSPOS register.php: leaving #item or #customer writes its hint into the box ($(this).val(hint)), and a click
    // empties a box that holds a hint (clear_fields: the value matched against "item hint|customer hint")
    var hinted = function (input) {
        return input && input.matches && input.matches('#rpos-register #item[data-rpos-hint], #rpos-register #customer[data-rpos-hint]');
    };
    var holdsHint = function (value) {
        var hints = [$('item'), $('customer')].filter(Boolean).map(function (box) { return box.getAttribute('data-rpos-hint'); });
        try {
            return new RegExp(hints.join('|')).test(value);
        } catch (e) {
            return hints.some(function (hint) { return value.indexOf(hint) !== -1; });
        }
    };
    document.addEventListener('focusout', function (event) {
        if (hinted(event.target)) { event.target.value = event.target.getAttribute('data-rpos-hint'); }
    });
    document.addEventListener('click', function (event) {
        if (hinted(event.target) && holdsHint(event.target.value)) { event.target.value = ''; }
    });
    // and the first key typed or scanned into a box that shows only its hint (the focus put back in it): the hint goes
    // first, so a scan is never written into the hint (#103)
    document.addEventListener('keydown', function (event) {
        var input = event.target;
        if (hinted(input) && input.value !== '' && input.value === input.getAttribute('data-rpos-hint') && event.key && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) { input.value = ''; }
    }, true);
    // and a double click searches the box's text again ($(this).autocomplete('search'): jQuery UI needs one character)
    document.addEventListener('dblclick', function (event) {
        var input = event.target;
        var list = hinted(input) ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null;
        if (!list || input.value.trim() === '' || !window.htmx) { return; }
        window.htmx.ajax('GET', input.getAttribute('hx-get'), { source: input, target: list, swap: 'innerHTML' });
    });

    // ---------------------------------------------------------------- suggestions

    var listFor = function (input) {
        return input ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null;
    };

    var closeSuggestions = function (list) {
        if (!list) { return; }
        list.innerHTML = '';
        var input = $(list.getAttribute('data-for'));
        if (input) { input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    };

    var options = function (list) {
        return list ? Array.prototype.slice.call(list.querySelectorAll('.rpos-suggest-item')) : [];
    };

    var highlight = function (input, list, step) {
        var all = options(list);
        if (all.length === 0) { return; }
        var current = all.findIndex(function (o) { return o.getAttribute('aria-selected') === 'true'; });
        var next = current === -1 ? (step > 0 ? 0 : all.length - 1) : (current + step + all.length) % all.length;
        all.forEach(function (o, i) { o.setAttribute('aria-selected', i === next ? 'true' : 'false'); });
        all[next].scrollIntoView({ block: 'nearest' });
        input.setAttribute('aria-activedescendant', all[next].id);
    };

    var choose = function (input, value) {
        var list = listFor(input);
        if (input._rposTimer) { clearTimeout(input._rposTimer); }
        input.value = value;
        closeSuggestions(list);
        var form = input.id === 'amount_tendered' ? $('add_payment_form') : input.form;
        if (form) { form.requestSubmit(); }
    };

    document.addEventListener('keydown', function (event) {
        var input = event.target;
        if (!input || !input.matches || !input.matches('#item, #customer, #amount_tendered')) { return; }
        var list = listFor(input);
        var all = options(list);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (all.length) { event.preventDefault(); highlight(input, list, event.key === 'ArrowDown' ? 1 : -1); }
            return;
        }
        if (event.key === 'Escape' && all.length) {
            event.preventDefault();
            event.stopPropagation();
            input._rposEscaped = true;
            closeSuggestions(list);
            return;
        }
        if (event.key !== 'Enter') { return; }
        var picked = all.find(function (o) { return o.getAttribute('aria-selected') === 'true'; });
        if (input.id === 'customer') {
            event.preventDefault();
            // the typed text is not a customer: Enter takes the highlighted one, or the first suggestion
            picked = picked || all[0];
            if (picked) { choose(input, picked.getAttribute('data-value')); }
            return;
        }
        if (picked) {
            event.preventDefault();
            choose(input, picked.getAttribute('data-value'));
            return;
        }
        // a scan or a typed number: the form is sent as it is (Enter adds the item / adds the payment)
        closeSuggestions(list);
        if (input.id === 'amount_tendered') {
            event.preventDefault();
            $('add_payment_form').requestSubmit();
        }
    }, true);

    // mousedown keeps the focus in the field while an option is picked
    document.addEventListener('mousedown', function (event) {
        var option = event.target.closest ? event.target.closest('.rpos-suggest-item') : null;
        if (option) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = event.target.closest ? event.target.closest('.rpos-suggest-item') : null;
        if (option) {
            var list = option.closest('.rpos-suggest');
            var input = list ? $(list.getAttribute('data-for')) : null;
            if (input) { choose(input, option.getAttribute('data-value')); }
            return;
        }
        // a click elsewhere closes any open suggestions
        document.querySelectorAll('.rpos-suggest').forEach(function (list) {
            if (!list.contains(event.target) && event.target !== $(list.getAttribute('data-for'))) { closeSuggestions(list); }
        });
    });

    // an emptied field shows nothing; a stale answer (the field changed or went away) is dropped
    document.addEventListener('input', function (event) {
        var input = event.target;
        if (input && input.matches && input.matches('#item, #customer, #amount_tendered') && input.value.trim() === '') {
            closeSuggestions(listFor(input));
        }
    });

    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (target && target.classList && target.classList.contains('rpos-suggest')) {
            var input = $(target.getAttribute('data-for'));
            var elt = event.detail.requestConfig ? event.detail.requestConfig.elt : null;
            if (!input || !elt || !elt.isConnected || input.value.trim() === '' || document.activeElement !== input) {
                event.detail.shouldSwap = false;
            }
        }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail.target;
        if (target && target.classList && target.classList.contains('rpos-suggest')) {
            var input = $(target.getAttribute('data-for'));
            if (input) { input.setAttribute('aria-expanded', options(target).length ? 'true' : 'false'); }
        }
    });

    // the add form: the suggestions close as soon as the item is sent
    document.addEventListener('submit', function (event) {
        if (event.target && event.target.id === 'add_item_form') { closeSuggestions($('item_suggestions')); }
    }, true);

    // ---------------------------------------------------------------- payment type, pay bar

    document.addEventListener('change', function (event) {
        if (event.target && event.target.id === 'payment_types') { checkPaymentType(); }
    });

    document.addEventListener('click', function (event) {
        var bar = event.target.closest ? event.target.closest('[data-scroll-to]') : null;
        if (bar) {
            event.preventDefault();
            var to = $(bar.getAttribute('data-scroll-to'));
            if (to) { to.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        }
    });

    // ---------------------------------------------------------------- the dialog (public/js/rpos-dialog.js)

    // closes the slide-over (rpos-dialog.js listens for this event)
    var closeDialog = function () {
        var dialog = $('rpos-dialog');
        if (dialog && dialog.open) { document.dispatchEvent(new CustomEvent('rpos-dialog-close')); }
    };

    // Unsuspend (in the Suspended list) redraws the register, then the list closes (RadOSPOS posted it and reloaded)
    document.addEventListener('htmx:afterRequest', function (event) {
        var elt = event.detail.elt;
        if (elt && elt.hasAttribute && elt.hasAttribute('data-dialog-close-after') && event.detail.successful) { closeDialog(); }
    });

    // Esc closes the dialog (on keydown); its keyup must not then cancel the sale
    var escapedDialog = false;
    document.addEventListener('cancel', function (event) {
        if (event.target && event.target.id === 'rpos-dialog') { escapedDialog = true; }
    }, true);

    // closed: the focus goes back to the button that opened it; when that button is gone (the register was redrawn:
    // a new customer chosen, a sale unsuspended) the register takes it again, as RadOSPOS's reloaded page did
    document.addEventListener('close', function (event) {
        if (!event.target || event.target.id !== 'rpos-dialog' || !$('rpos-register')) { return; }
        setTimeout(function () {
            var active = document.activeElement;
            if (!active || active === document.body || !document.contains(active)) { drawn(); }
        }, 0);
    }, true);

    // ---------------------------------------------------------------- what the server refused

    document.addEventListener('htmx:responseError', function (event) {
        var box = $('rpos-register-messages');
        if (!box) { return; }
        // a refusal that explains itself (HX-Trigger) is already a toast (the New Item form, public/js/rpos-dialog.js)
        if (event.detail.xhr.getResponseHeader('HX-Trigger')) { return; }
        var text = event.detail.xhr.responseText || ('HTTP ' + event.detail.xhr.status);
        var alert = document.createElement('div');
        alert.className = 'tw-alert tw-alert-danger tw-pr-[35px] phone:tw-mx-2 phone:tw-mb-2';
        alert.setAttribute('role', 'alert');
        var tmp = document.createElement('div');
        tmp.innerHTML = text;
        alert.textContent = (tmp.textContent || text).trim();
        box.replaceChildren(alert);
        closeDialog();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    // ---------------------------------------------------------------- keyboard shortcuts (RadOSPOS register.php)

    var click = function (id) { var el = $(id); if (el && !el.disabled) { el.click(); } };
    var focusSelect = function (id) { var el = $(id); if (el && !el.disabled) { el.focus(); if (el.select) { el.select(); } } };

    document.addEventListener('keyup', function (event) {
        if (!$('rpos-register')) { return; }
        if (event.altKey) {
            switch (event.key) {
                case '1': focusSelect('item'); break;
                case '2': focusSelect('customer'); break;
                case '3': click('suspend_sale_button'); break;
                case '4': click('show_suspended_sales_button'); break;
                case '5': focusSelect('amount_tendered'); break;
                case '6': click('add_payment_button'); break;
                case '7':
                    if ($('add_payment_button')) { completeAfterPayment = true; click('add_payment_button'); } else { click('finish_sale_button'); }
                    break;
                case '8': click('finish_invoice_quote_button'); break;
                case '9': click('show_keyboard_help'); break;
            }
            return;
        }
        if (event.key === 'Escape') {
            var input = event.target;
            if (input && input._rposEscaped) { input._rposEscaped = false; return; }
            if (escapedDialog) { escapedDialog = false; return; }
            if (anyDialogOpen()) { return; }
            click('cancel_sale_button');
        }
    });

    // ---------------------------------------------------- New Item, New Customer (RadOSPOS table_support.handle_submit)

    // the item form of the New Item dialog was saved (Submit closes the dialog, New keeps it open for the next
    // item; public/js/rpos-dialog.js): the new item goes into the sale at the register's stock location.
    // The customer form of New Customer was saved: the new customer is chosen for the sale (#select_customer_form).
    document.addEventListener('rpos-table-refresh', function (event) {
        var detail = event.detail || {};
        if (!detail.highlight) { return; }
        var id = String(detail.highlight).split(':')[0];
        if (detail.table === 'items' && $('item') && $('add_item_form')) {
            $('item').value = id;
            $('add_item_form').requestSubmit();
        } else if (detail.table === 'customers' && $('customer') && $('select_customer_form')) {
            $('customer').value = id;
            $('select_customer_form').requestSubmit();
        }
    });

    // ---------------------------------------------------------------- receipt

    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('[data-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    var receiptPage = function () {
        var page = $('rpos-receipt-page');
        if (!page || page.dataset.printAfterSale !== '1') { return; }
        window.addEventListener('load', function () {
            window.print();
            // RadOSPOS: after the print, back to the register (print_delay_autoreturn seconds)
            setTimeout(function () { window.location.href = page.dataset.salesUrl; }, (parseInt(page.dataset.autoreturn, 10) || 0) * 1000);
        });
    };

    // ---------------------------------------------------------------- start

    document.addEventListener('htmx:afterSettle', function (event) {
        if (event.detail.target && event.detail.target.id === 'rpos-register') { drawn(); }
    });

    var start = function () {
        if ($('rpos-register')) { drawn(); }
        receiptPage();
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
