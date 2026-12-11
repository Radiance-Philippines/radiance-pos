/*
 * The receiving screen's behaviour (no jQuery), as the cashier's public/js/rpos-sales.js does it: the item and supplier
 * suggestions (HTMX fetches them 300 ms after typing; arrows + Enter pick one, a scan's Enter adds the item), the item
 * box focused after every draw and its hint written into the box when it is left (no placeholder there), a new item
 * or supplier saved in the slide-over goes into the receiving, the receipt's print
 * (and "Print After Sale": print, then back to the receiving screen), and the Edit dialog: its supplier box and its
 * red Delete button, asked first. HTMX redraws #rpos-register after every action; this file only listens on
 * document, so it keeps working across the swaps.
 */
(function () {
    'use strict';

    /** The rpos-table-refresh event's detail (the server's HX-Trigger: a form of the slide-over was saved) */
    interface TableRefreshDetail {
        table?: string;
        /** the saved row's id (a few: "id:id") */
        highlight?: string;
    }
    /** The rpos-receivings-deleted event's detail (receivings/delete's HX-Trigger: where to go back to) */
    interface DeletedDetail {
        url: string;
    }

    var $ = function <T extends HTMLElement = HTMLElement>(id: string) { return document.getElementById(id) as T | null; };

    // ---------------------------------------------------------------- the screen after every draw

    var anyDialogOpen = function () {
        var slide = $<HTMLDialogElement>('rpos-dialog');
        return !!(slide && slide.open);
    };

    // the item box takes the focus on every draw, whatever the screen (a touch screen too: there with its keyboard down
    // until it is tapped, #239, rpos.js rposQuietFocus)
    var drawn = function () {
        if ($('item') && !anyDialogOpen()) {
            (window.rposQuietFocus || function (el) { el!.focus(); })($('item'));
        }
    };

    // ---------------------------------------------------------------- the hint in the item and supplier boxes

    // leaving the item or supplier box sets its value attribute to the hint, a click sets it to '': the box shows the
    // hint, or nothing, only while nothing has been typed into it; typed text stays
    var hintBox = function (input: HTMLInputElement | null) {
        return input && input.matches && input.matches('#rpos-register #item[data-rpos-hint], #rpos-register #supplier[data-rpos-hint]');
    };
    document.addEventListener('focusout', function (event) {
        if (hintBox(event.target as HTMLInputElement)) { (event.target as HTMLInputElement).setAttribute('value', (event.target as HTMLInputElement).getAttribute('data-rpos-hint')!); }
    });
    // a box whose text IS the hint (its value set, so the attribute no longer shows through: the focus put back in it
    // after a supplier was chosen) is emptied too, by a click or by the first key typed or scanned into it, so what is
    // typed is never written into the middle of the hint (#103: a scan after choosing the supplier found nothing)
    var holdsHint = function (input: HTMLInputElement) { return input.value !== '' && input.value === input.getAttribute('data-rpos-hint'); };
    document.addEventListener('click', function (event) {
        if (hintBox(event.target as HTMLInputElement)) {
            (event.target as HTMLInputElement).setAttribute('value', '');
            if (holdsHint(event.target as HTMLInputElement)) { (event.target as HTMLInputElement).value = ''; }
        }
    });
    document.addEventListener('keydown', function (event) {
        var input = event.target as HTMLInputElement;
        if (hintBox(input) && holdsHint(input) && event.key && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) { input.value = ''; }
    }, true);

    // ---------------------------------------------------------------- suggestions (#item, #supplier)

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

    var choose = function (input: HTMLInputElement, value: string) {
        input.value = value;
        closeSuggestions(listFor(input));
        if (input.form) { input.form.requestSubmit(); }
    };

    var screenBox = function (input: HTMLInputElement | null) {
        return input && input.matches && input.matches('#rpos-register #item, #rpos-register #supplier');
    };

    document.addEventListener('keydown', function (event) {
        var input = event.target as HTMLInputElement;
        if (!screenBox(input)) { return; }
        var list = listFor(input);
        var all = options(list);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (all.length) { event.preventDefault(); highlight(input, list, event.key === 'ArrowDown' ? 1 : -1); }
            return;
        }
        if (event.key === 'Escape' && all.length) {
            event.preventDefault();
            closeSuggestions(list);
            return;
        }
        if (event.key !== 'Enter') { return; }
        var picked = all.find(function (o) { return o.getAttribute('aria-selected') === 'true'; });
        if (input.id === 'supplier') {
            event.preventDefault();
            // the typed text is not a supplier: Enter takes the highlighted one, or the first suggestion
            picked = picked || all[0];
            if (picked) { choose(input, picked.getAttribute('data-value')!); }
            return;
        }
        if (picked) {
            event.preventDefault();
            choose(input, picked.getAttribute('data-value')!);
            return;
        }
        // a scan or a typed number: the form is sent as it is (Enter adds the item)
        closeSuggestions(list);
    }, true);

    // mousedown keeps the focus in the box while an option is picked
    document.addEventListener('mousedown', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('.rpos-suggest-item') : null;
        if (option) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('#rpos-register .rpos-suggest-item') : null;
        if (option) {
            var list = option.closest('.rpos-suggest');
            var input = list ? $<HTMLInputElement>(list.getAttribute('data-for')!) : null;
            if (input) { choose(input, option.getAttribute('data-value')!); }
            return;
        }
        document.querySelectorAll('#rpos-register .rpos-suggest').forEach(function (list) {
            if (!list.contains(event.target as Node | null) && event.target !== $(list.getAttribute('data-for')!)) { closeSuggestions(list); }
        });
    });

    document.addEventListener('input', function (event) {
        if (screenBox(event.target as HTMLInputElement) && (event.target as HTMLInputElement).value.trim() === '') { closeSuggestions(listFor(event.target as HTMLInputElement)); }
    });

    // a late answer for a box that was emptied, left or redrawn is dropped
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

    document.addEventListener('submit', function (event) {
        if (event.target && ((event.target as Element).id === 'add_item_form' || (event.target as Element).id === 'select_supplier_form')) {
            document.querySelectorAll('#rpos-register .rpos-suggest').forEach(closeSuggestions);
        }
    }, true);

    // ---------------------------------------------------------------- what the server refused

    document.addEventListener('htmx:responseError', function (event) {
        var box = $('rpos-register-messages');
        if (!box) { return; }
        if (event.detail.xhr.getResponseHeader('HX-Trigger')) { return; }
        var text = event.detail.xhr.responseText || ('HTTP ' + event.detail.xhr.status);
        var alert = document.createElement('div');
        alert.className = 'tw-alert tw-alert-danger tw-pr-[35px] phone:tw-mx-2 phone:tw-mb-2';
        alert.setAttribute('role', 'alert');
        var tmp = document.createElement('div');
        tmp.innerHTML = text;
        alert.textContent = (tmp.textContent || text).trim();
        box.replaceChildren(alert);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    // ---------------------------------------------------------------- New Item / New Supplier

    // a form of the slide-over was saved (public/js/rpos-dialog.js sends rpos-table-refresh): a new item goes into the
    // receiving, a new supplier becomes its supplier
    document.addEventListener('rpos-table-refresh', function (event) {
        var detail: TableRefreshDetail = (event as CustomEvent<TableRefreshDetail | null>).detail || {};
        if (!detail.highlight || !$('rpos-register')) { return; }
        var id = String(detail.highlight).split(':')[0];
        if (detail.table === 'items' && $('item') && $('add_item_form')) {
            $<HTMLInputElement>('item')!.value = id;
            $<HTMLFormElement>('add_item_form')!.requestSubmit();
        } else if (detail.table === 'suppliers' && $('supplier') && $('select_supplier_form')) {
            $<HTMLInputElement>('supplier')!.value = id;
            $<HTMLFormElement>('select_supplier_form')!.requestSubmit();
        }
    });

    // ---------------------------------------------------------------- the Edit dialog (views/form.php)

    // its footer gets the red Delete button (data-btn-delete on the link that opened it)
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (!target || target.id !== 'rpos-dialog-message') { return; }
        var elt = event.detail.requestConfig && event.detail.requestConfig.elt;
        var link = elt && elt.closest ? elt.closest('[data-rpos-dialog]') : null;
        var bar = $('rpos-dialog-buttons');
        if (!link || !bar || !link.hasAttribute('data-btn-delete') || !target.querySelector('[data-rpos-receivings-edit]')) { return; }
        if (bar.querySelector('[data-rpos-dialog-action="delete"]')) { return; }
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-danger';
        b.id = 'delete';
        b.setAttribute('data-rpos-dialog-action', 'delete');
        // its leading icon (#179), as the dialog's own footer buttons (rpos-dialog.js)
        b.innerHTML = '<span class="glyphicon glyphicon-trash rpos-icon" aria-hidden="true"></span>';
        b.appendChild(document.createTextNode(link.getAttribute('data-btn-delete')!));
        bar.appendChild(b);
    });

    // asked first (a confirm); runs before the dialog's own click handler
    document.addEventListener('click', function (event) {
        var button = (event.target as Element).closest ? (event.target as Element).closest('#rpos-dialog-buttons [data-rpos-dialog-action="delete"]') : null;
        if (!button) { return; }
        var form = document.querySelector('#rpos-dialog-message [data-rpos-receivings-edit]');
        if (!form) { return; }
        var question = form.getAttribute('data-confirm-delete');
        if (question && !window.confirm(question)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    // the supplier box: a pick puts the name in the box and the id in the hidden field; an emptied box clears it
    var pickList = function (input: HTMLInputElement | null) { return input ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null; };
    var pick = function (input: HTMLInputElement, option: Element) {
        var hidden = $<HTMLInputElement>(input.getAttribute('data-rpos-pick')!);
        input.value = option.getAttribute('data-name')!;
        if (hidden) { hidden.value = option.getAttribute('data-value')!; }
        closeSuggestions(pickList(input));
    };

    document.addEventListener('input', function (event) {
        var input = event.target as HTMLInputElement;
        if (!input.matches || !input.matches('#receivings_edit_form [data-rpos-pick]')) { return; }
        if (input.value.trim() === '') {
            var hidden = $<HTMLInputElement>(input.getAttribute('data-rpos-pick')!);
            if (hidden) { hidden.value = ''; }
            closeSuggestions(pickList(input));
        }
    });

    document.addEventListener('keydown', function (event) {
        var input = event.target as HTMLInputElement;
        if (!input.matches || !input.matches('#receivings_edit_form [data-rpos-pick]')) { return; }
        var list = pickList(input);
        var all = options(list);
        if (all.length === 0) { return; }
        var current = all.findIndex(function (o) { return o.getAttribute('aria-selected') === 'true'; });
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            highlight(input, list, event.key === 'ArrowDown' ? 1 : -1);
        } else if (event.key === 'Enter') {
            // Enter picks (the dialog's Enter = Submit waits until the list is closed)
            event.preventDefault();
            event.stopImmediatePropagation();
            pick(input, all[current === -1 ? 0 : current]);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeSuggestions(list);
        }
    }, true);

    document.addEventListener('click', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('#receivings_edit_form .rpos-suggest-item') : null;
        if (option) {
            var list = option.closest('.rpos-suggest');
            var input = list ? $<HTMLInputElement>(list.getAttribute('data-for')!) : null;
            if (input) { pick(input, option); }
            return;
        }
        document.querySelectorAll('#receivings_edit_form .rpos-suggest').forEach(function (list) {
            if (!list.contains(event.target as Node | null)) { closeSuggestions(list); }
        });
    });

    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.closest || !target.closest('#receivings_edit_form') || !target.classList.contains('rpos-suggest')) { return; }
        var input = $<HTMLInputElement>(target.getAttribute('data-for')!);
        if (!input || input.value.trim() === '' || document.activeElement !== input) { event.detail.shouldSwap = false; }
    });

    // saved: the receipt shows the receiving as it now is; deleted: back to the receiving screen
    document.addEventListener('rpos-receivings-saved', function () {
        if ($('rpos-receipt-page')) { setTimeout(function () { window.location.reload(); }, 600); }
    });
    document.addEventListener('rpos-receivings-deleted', function (event) {
        var url = (event as CustomEvent<DeletedDetail | null>).detail && (event as CustomEvent<DeletedDetail | null>).detail!.url;
        var next = url ? new URL(url, window.location.href) : null;
        // only ever onward within this site
        if (next && next.origin === window.location.origin) { setTimeout(function () { window.location.assign(next!.href); }, 600); }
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
            // after the print, back to the receiving screen (print_delay_autoreturn seconds)
            printReceipt(false, function () {
                setTimeout(function () { window.location.href = page!.dataset.receivingsUrl!; }, (parseInt(page!.dataset.autoreturn!, 10) || 0) * 1000);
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
