/*
 * The cashier's page behaviour (no jQuery): the item / customer /
 * gift card suggestions (HTMX fetches them, 300 ms after typing; arrows + Enter pick one, a scan's Enter adds the
 * item), the payment type switch, the Alt+1..9 / Esc shortcuts, the new customer / item going
 * into the sale once its form in the slide-over (public/js/rpos-dialog.js: Suspended, Shortcuts, New Customer, New
 * Item) is saved, and the receipt's print. HTMX redraws #rpos-register after every action; this file only listens
 * on document, so it keeps working across the swaps.
 */
(function () {
    'use strict';

    /** What the register's draw leaves in #payment_details' data-payment (modules/sales/views/register.php) */
    interface PaymentState {
        cash_mode: string;
        total: string;
        non_cash_total: string;
        amount_due: string;
        cash_amount_due: string;
        tendered: string;
        tendered_cash: string;
        giftcard: string;
        cash: string;
        label_tendered: string;
        label_giftcard: string;
        signed_inputmode: string;
    }
    /** #item, #customer, #amount_tendered: what this file keeps on the box between its events */
    interface SuggestBox extends HTMLInputElement {
        /** a typing delay's timer (set by none now: choose() still clears it) */
        _rposTimer?: number;
        /** Esc closed its suggestions: the keyup that follows must not cancel the sale */
        _rposEscaped?: boolean;
    }
    /** The rpos-table-refresh event's detail (the server's HX-Trigger: a form of the slide-over was saved) */
    interface TableRefreshDetail {
        table?: string;
        /** the saved row's id (a few: "id:id") */
        highlight?: string;
    }

    var $ = function <T extends HTMLElement = HTMLElement>(id: string) { return document.getElementById(id) as T | null; };
    var finePointer = window.matchMedia && window.matchMedia('(pointer: fine)').matches;
    var completeAfterPayment = false;

    // ---------------------------------------------------------------- the register after every draw

    var paymentState = function (): PaymentState | null {
        var box = $('payment_details');
        if (!box || !box.dataset.payment) { return null; }
        try { return JSON.parse(box.dataset.payment) as PaymentState; } catch (e) { return null; }
    };

    // the total, the change and the tendered box follow the payment type
    var checkPaymentType = function () {
        var state = paymentState();
        var select = $<HTMLSelectElement>('payment_types');
        var input = $<HTMLInputElement>('amount_tendered');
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
        var slide = $<HTMLDialogElement>('rpos-dialog');
        return !!(slide && slide.open);
    };

    // the item box takes the focus on every draw, whatever the screen (a touch screen too: there with its keyboard down
    // until it is tapped, #239, rpos.js rposQuietFocus); a sale refused
    // for the special-discount buyer's missing ID number puts the cashier in that field instead (#85)
    // a touch screen (#246; owner, 2026-11-08: "over load naman sa information ... lalo na sa android tablet"; dialog
    // "Register's extra buttons"): On hold, Sales by day, Cash-in / Cash-out and Shortcuts move into one "More" menu, each
    // the same button (its dialog, its link); the search, the tiles and the cart stay. A PC with a mouse keeps the row
    var MORE = ['show_suspended_sales_button', 'sales_takings_button', 'rpos_ewallet_button', 'show_keyboard_help'];
    var touchScreen = window.matchMedia ? window.matchMedia('(max-width: 767px), (hover: none) and (pointer: coarse)') : null;
    var gather = function () {
        var more = document.querySelector<HTMLElement>('[data-rpos-more]');
        if (!more || !touchScreen || !touchScreen.matches) { return; }
        var menu = more.querySelector('[data-rpos-more-menu]')!;
        MORE.forEach(function (id) {
            var button = $(id);
            if (!button || menu.contains(button)) { return; }
            var holder = button.parentNode as HTMLElement | null;
            button.setAttribute('role', 'menuitem');
            button.classList.remove('touch:tw-hidden');
            menu.appendChild(button);
            if (holder && holder.tagName === 'LI' && holder.children.length === 0) { holder.hidden = true; }
        });
        more.hidden = menu.children.length === 0;
    };
    var moreOpen = function (more: Element, on: boolean) {
        var menu = more.querySelector<HTMLElement>('[data-rpos-more-menu]')!;
        menu.hidden = !on;
        more.querySelector('[data-rpos-more-open]')!.setAttribute('aria-expanded', on ? 'true' : 'false');
    };
    document.addEventListener('click', function (event) {
        var open = (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-more-open]') : null;
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-more]'), function (more: Element) {
            if (open && more.contains(open)) { moreOpen(more, more.querySelector<HTMLElement>('[data-rpos-more-menu]')!.hidden as boolean); return; }
            // anything else, a choice in the menu too: it closes (the choice still does its work)
            moreOpen(more, false);
        });
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') { return; }
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-more]'), function (more: Element) {
            if (!more.querySelector<HTMLElement>('[data-rpos-more-menu]')!.hidden) { moreOpen(more, false); more.querySelector<HTMLElement>('[data-rpos-more-open]')!.focus(); }
        });
    });

    var drawn = function () {
        gather();
        checkPaymentType();
        // and a return refused for its receipt or reason (#350) puts the cashier in the field to fix (the reason's picker
        // button, its select being hidden)
        var missing = document.querySelector<HTMLInputElement>('#rpos-buyer input[aria-invalid="true"]')
            || document.querySelector<HTMLInputElement>('#rpos-return .has-error input, #rpos-return .has-error .dropdown-toggle');
        if (missing && !anyDialogOpen()) {
            missing.focus();
        } else if ($('item') && !anyDialogOpen()) {
            // Tiles (#188): the box takes the focus where it is, the page stays at the tile just tapped
            (window.rposQuietFocus || function (el, o) { el!.focus(o); })($<HTMLInputElement>('item'), $('item')!.hasAttribute('data-rpos-tiles-search') ? { preventScroll: true } : undefined);
        }
        // "Open the cash count first" (#94): the opening cash is ready to type (or to confirm with Enter)
        var opening = $<HTMLInputElement>('rpos-cash-open-amount');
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

    // leaving #item or #customer writes its hint into the box, and a click empties a box that holds a hint (the value
    // matched against the item or customer hint)
    var hinted = function (input: HTMLInputElement | null) {
        return input && input.matches && input.matches('#rpos-register #item[data-rpos-hint], #rpos-register #customer[data-rpos-hint]');
    };
    var holdsHint = function (value: string) {
        var hints = ([$('item'), $('customer')].filter(Boolean) as HTMLElement[]).map(function (box) { return box.getAttribute('data-rpos-hint')!; });
        try {
            return new RegExp(hints.join('|')).test(value);
        } catch (e) {
            return hints.some(function (hint) { return value.indexOf(hint) !== -1; });
        }
    };
    document.addEventListener('focusout', function (event) {
        if (hinted(event.target as HTMLInputElement)) { (event.target as HTMLInputElement).value = (event.target as HTMLInputElement).getAttribute('data-rpos-hint')!; }
    });
    document.addEventListener('click', function (event) {
        if (hinted(event.target as HTMLInputElement) && holdsHint((event.target as HTMLInputElement).value)) { (event.target as HTMLInputElement).value = ''; }
    });
    // and the first key typed or scanned into a box that shows only its hint (the focus put back in it): the hint goes
    // first, so a scan is never written into the hint (#103)
    document.addEventListener('keydown', function (event) {
        var input = event.target as HTMLInputElement;
        if (hinted(input) && input.value !== '' && input.value === input.getAttribute('data-rpos-hint') && event.key && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) { input.value = ''; }
    }, true);
    // and a double click searches the box's text again ($(this).autocomplete('search'): jQuery UI needs one character)
    document.addEventListener('dblclick', function (event) {
        var input = event.target as HTMLInputElement;
        var list = hinted(input) ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null;
        if (!list || input.value.trim() === '' || !window.htmx) { return; }
        window.htmx.ajax('GET', input.getAttribute('hx-get')!, { source: input, target: list, swap: 'innerHTML' });
    });

    // ---------------------------------------------------------------- suggestions

    var listFor = function (input: HTMLInputElement | null) {
        return input ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null;
    };

    var closeSuggestions = function (list: Element | null) {
        if (!list) { return; }
        list.innerHTML = '';
        var input = $(list.getAttribute('data-for')!);
        if (input) { input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    };

    var options = function (list: Element | null): HTMLElement[] {
        return list ? Array.prototype.slice.call(list.querySelectorAll('.rpos-suggest-item')) : [];
    };

    var highlight = function (input: HTMLInputElement, list: Element | null, step: number) {
        var all = options(list);
        if (all.length === 0) { return; }
        var current = all.findIndex(function (o) { return o.getAttribute('aria-selected') === 'true'; });
        var next = current === -1 ? (step > 0 ? 0 : all.length - 1) : (current + step + all.length) % all.length;
        all.forEach(function (o, i) { o.setAttribute('aria-selected', i === next ? 'true' : 'false'); });
        all[next].scrollIntoView({ block: 'nearest' });
        input.setAttribute('aria-activedescendant', all[next].id);
    };

    var choose = function (input: SuggestBox, value: string) {
        var list = listFor(input);
        if (input._rposTimer) { clearTimeout(input._rposTimer); }
        input.value = value;
        closeSuggestions(list);
        var form = input.id === 'amount_tendered' ? $<HTMLFormElement>('add_payment_form') : input.form;
        if (form) { form.requestSubmit(); }
    };

    document.addEventListener('keydown', function (event) {
        var input = event.target as SuggestBox | null;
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
            if (picked) { choose(input, picked.getAttribute('data-value')!); }
            return;
        }
        if (picked) {
            event.preventDefault();
            choose(input, picked.getAttribute('data-value')!);
            return;
        }
        // a scan or a typed number: the form is sent as it is (Enter adds the item / adds the payment)
        closeSuggestions(list);
        if (input.id === 'amount_tendered') {
            event.preventDefault();
            $<HTMLFormElement>('add_payment_form')!.requestSubmit();
        }
    }, true);

    // mousedown keeps the focus in the field while an option is picked
    document.addEventListener('mousedown', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('.rpos-suggest-item') : null;
        if (option) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('.rpos-suggest-item') : null;
        if (option) {
            var list = option.closest('.rpos-suggest');
            var input = list ? $<SuggestBox>(list.getAttribute('data-for')!) : null;
            if (input) { choose(input, option.getAttribute('data-value')!); }
            return;
        }
        // a click elsewhere closes any open suggestions
        document.querySelectorAll('.rpos-suggest').forEach(function (list) {
            if (!list.contains(event.target as Node | null) && event.target !== $(list.getAttribute('data-for')!)) { closeSuggestions(list); }
        });
    });

    // an emptied field shows nothing; a stale answer (the field changed or went away) is dropped
    document.addEventListener('input', function (event) {
        var input = event.target as HTMLInputElement | null;
        if (input && input.matches && input.matches('#item, #customer, #amount_tendered') && input.value.trim() === '') {
            closeSuggestions(listFor(input));
        }
    });

    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (target && target.classList && target.classList.contains('rpos-suggest')) {
            var input = $<HTMLInputElement>(target.getAttribute('data-for')!);
            var elt = event.detail.requestConfig ? event.detail.requestConfig.elt : null;
            if (!input || !elt || !elt.isConnected || input.value.trim() === '' || document.activeElement !== input) {
                event.detail.shouldSwap = false;
            }
        }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail.target;
        if (target && target.classList && target.classList.contains('rpos-suggest')) {
            var input = $(target.getAttribute('data-for')!);
            if (input) { input.setAttribute('aria-expanded', options(target).length ? 'true' : 'false'); }
        }
    });

    // the add form: the suggestions close as soon as the item is sent
    document.addEventListener('submit', function (event) {
        if (event.target && (event.target as Element).id === 'add_item_form') { closeSuggestions($('item_suggestions')); }
    }, true);

    // ---------------------------------------------------------------- payment type, pay bar

    document.addEventListener('change', function (event) {
        if (event.target && (event.target as Element).id === 'payment_types') { checkPaymentType(); }
    });

    document.addEventListener('click', function (event) {
        var bar = (event.target as Element).closest ? (event.target as Element).closest('[data-scroll-to]') : null;
        if (bar) {
            event.preventDefault();
            var to = $(bar.getAttribute('data-scroll-to')!);
            if (to) { to.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        }
    });

    // ---------------------------------------------------------------- the dialog (public/js/rpos-dialog.js)

    // closes the slide-over (rpos-dialog.js listens for this event)
    var closeDialog = function () {
        var dialog = $<HTMLDialogElement>('rpos-dialog');
        if (dialog && dialog.open) { document.dispatchEvent(new CustomEvent('rpos-dialog-close')); }
    };

    // Unsuspend (in the Suspended list) redraws the register, then the list closes
    document.addEventListener('htmx:afterRequest', function (event) {
        var elt = event.detail.elt;
        if (elt && elt.hasAttribute && elt.hasAttribute('data-dialog-close-after') && event.detail.successful) { closeDialog(); }
    });

    // Esc closes the dialog (on keydown); its keyup must not then cancel the sale
    var escapedDialog = false;
    document.addEventListener('cancel', function (event) {
        if (event.target && (event.target as Element).id === 'rpos-dialog') { escapedDialog = true; }
    }, true);

    // closed: the focus goes back to the button that opened it; when that button is gone (the register was redrawn:
    // a new customer chosen, a sale unsuspended) the register takes it again
    document.addEventListener('close', function (event) {
        if (!event.target || (event.target as Element).id !== 'rpos-dialog' || !$('rpos-register')) { return; }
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
        // the refusal's words only: parsed apart from the page, nothing in it runs or loads
        var parsed = new DOMParser().parseFromString(text, 'text/html');
        alert.textContent = (parsed.body.textContent || text).trim();
        box.replaceChildren(alert);
        closeDialog();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    // ---------------------------------------------------------------- keyboard shortcuts

    var click = function (id: string) { var el = $<HTMLButtonElement>(id); if (el && !el.disabled) { el.click(); } };
    var focusSelect = function (id: string) { var el = $<HTMLInputElement>(id); if (el && !el.disabled) { el.focus(); if (el.select) { el.select(); } } };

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
            // the box whose Esc closed its suggestions (and a picker's button, public/js/rpos-picker.js)
            var input = event.target as (EventTarget & { _rposEscaped?: boolean }) | null;
            if (input && input._rposEscaped) { input._rposEscaped = false; return; }
            if (escapedDialog) { escapedDialog = false; return; }
            if (anyDialogOpen()) { return; }
            click('cancel_sale_button');
        }
    });

    // ---------------------------------------------------- New Item, New Customer

    // the item form of the New Item dialog was saved (Submit closes the dialog, New keeps it open for the next
    // item; public/js/rpos-dialog.js): the new item goes into the sale at the register's stock location, never as a
    // return (owner, 2026-11-09: it was never sold): not in Return mode, and new_item tells sales/add, which refuses
    // it when the mode changed meanwhile (another tab).
    // The customer form of New Customer was saved: the new customer is chosen for the sale (#select_customer_form).
    document.addEventListener('rpos-table-refresh', function (event) {
        var detail: TableRefreshDetail = (event as CustomEvent<TableRefreshDetail | null>).detail || {};
        if (!detail.highlight) { return; }
        var id = String(detail.highlight).split(':')[0];
        var wrapper = $('register_wrapper');
        if (detail.table === 'items' && $('item') && $('add_item_form')) {
            if (wrapper && wrapper.getAttribute('data-rpos-mode') === 'return') { return; }
            var flag = document.createElement('input');
            flag.type = 'hidden';
            flag.name = 'new_item';
            flag.value = '1';
            $('add_item_form')!.appendChild(flag);
            $<HTMLInputElement>('item')!.value = id;
            // rpos-scan.js takes the flag with the code at this Enter, so it holds even when the add waits its turn
            $<HTMLFormElement>('add_item_form')!.requestSubmit();
            flag.remove();
        } else if (detail.table === 'customers' && $('customer') && $('select_customer_form')) {
            $<HTMLInputElement>('customer')!.value = id;
            $<HTMLFormElement>('select_customer_form')!.requestSubmit();
        }
    });

    // ---------------------------------------------------------------- receipt

    // straight to this device's thermal printer when one is set (ts/rpos-printer.ts, #383); else, or if that fails,
    // the browser's print as it always was
    var printReceipt = function (gesture: boolean, done?: () => void) {
        if (window.RposPrinter) { window.RposPrinter.print(gesture, done); return; }
        window.print();
        if (done) { done(); }
    };

    document.addEventListener('click', function (event) {
        if ((event.target as Element).closest && (event.target as Element).closest('[data-print]')) {
            event.preventDefault();
            printReceipt(true);
        }
    });

    var receiptPage = function () {
        var page = $('rpos-receipt-page');
        if (!page || page.dataset.printAfterSale !== '1') { return; }
        window.addEventListener('load', function () {
            // after the print, back to the register (print_delay_autoreturn seconds)
            printReceipt(false, function () {
                setTimeout(function () { window.location.href = page!.dataset.salesUrl!; }, (parseInt(page!.dataset.autoreturn!, 10) || 0) * 1000);
            });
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
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(start);
})();
