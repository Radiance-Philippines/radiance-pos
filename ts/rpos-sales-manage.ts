/*
 * Daily Sales (modules/sales/views/manage.php), the list's and the sale dialog's browser part:
 * - Print (printdoc): the list on paper;
 * - a completed sale's dialog is read-only (#97); its footer gets a red Void button (data-btn-void on the row's link)
 *   while the sale may be voided: it asks for a reason first, then asks once, then posts the form with rpos_action void
 *   (public/js/rpos-dialog.js sends any footer action that way). There is no Delete / Restore;
 * - the dialog's Customer and Employee boxes: HTMX fetches the suggestions as you type (300 ms); a pick puts the name
 *   in the box and the id in the hidden field; an emptied box clears it; arrows + Enter pick, Esc closes the list.
 * The shared list (public/js/rpos-table.js) and dialog (public/js/rpos-dialog.js) do the rest.
 */
(function () {
    'use strict';

    var $ = function <T extends HTMLElement = HTMLElement>(id: string) { return document.getElementById(id) as T | null; };

    document.addEventListener('click', function (event) {
        if ((event.target as Element).closest && (event.target as Element).closest('[data-rpos-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    // ---------------------------------------------------------------- the dialog's Void (#97)
    // a completed sale opens read-only; its footer gets a red Void (data-btn-void on the row's link) while the sale may
    // be voided (the form's data-rpos-can-void="1": completed, its Z not closed, the sales_delete grant). The dialog
    // drawn again after a void (or a refusal) says whether it still may be, and the button follows.
    var syncVoid = function (link: Element | null) {
        var bar = $('rpos-dialog-buttons');
        if (!bar) { return; }
        var form = document.querySelector('#rpos-dialog-message [data-rpos-sale-locked]');
        var can = !!form && form.getAttribute('data-rpos-can-void') === '1';
        var button = bar.querySelector('[data-rpos-dialog-action="void"]');
        if (!can) {
            if (button) { button.remove(); }
            return;
        }
        if (button || !link || !link.hasAttribute('data-btn-void')) { return; }
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-danger';
        b.id = 'void';
        b.setAttribute('data-rpos-dialog-action', 'void');
        // its leading icon (#179), as the dialog's own footer buttons (rpos-dialog.js)
        b.innerHTML = '<span class="glyphicon glyphicon-ban rpos-icon" aria-hidden="true"></span>';
        b.appendChild(document.createTextNode(link.getAttribute('data-btn-void')!));
        bar.appendChild(b);
    };
    var opener: Element | null = null;
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (!target || target.id !== 'rpos-dialog-message') { return; }
        // TYPES: htmx's HtmxRequestConfig lacks elt (htmx:configRequest's triggerEvent writes it into the config, its detail)
        var elt = event.detail.requestConfig && (event.detail.requestConfig as RposHtmxDetail['requestConfig'] & { elt: Element }).elt;
        var link = elt && elt.closest ? elt.closest('[data-rpos-dialog]') : null;
        if (link) { opener = link; }
        syncVoid(link);
    });
    // the dialog's form drawn again (after a void, or with what to fix): its own wrapper is swapped
    document.addEventListener('htmx:load', function (event) {
        var el = event.detail && event.detail.elt;
        if (el && el.id === 'sales_edit_wrap' && el.closest && el.closest('#rpos-dialog-message')) {
            syncVoid(opener);
            // what changed is at the top: the VOID just recorded, or what to fix
            var top = el.querySelector('.rpos-void-banner') || el.querySelector('#error_message_box:not([hidden])');
            if (top) { el.scrollIntoView({ block: 'start' }); }
        }
    });

    // Void: a reason first (the fieldset is shown and the first reason focused), then asked once; runs before the
    // dialog's own click handler (public/js/rpos-dialog.js posts the form with rpos_action void). The server checks it all again.
    document.addEventListener('click', function (event) {
        var button = (event.target as Element).closest ? (event.target as Element).closest('#rpos-dialog-buttons [data-rpos-dialog-action="void"]') : null;
        if (!button) { return; }
        var form = document.querySelector('#rpos-dialog-message [data-rpos-sale-locked]');
        if (!form) { return; }
        var fieldset = form.querySelector('#rpos-sale-void');
        var chosen = form.querySelector('input[name="void_reason"]:checked');
        if (fieldset && !chosen) {
            event.preventDefault();
            event.stopImmediatePropagation();
            fieldset.classList.add('rpos-void-attention');
            fieldset.scrollIntoView({ block: 'center', behavior: 'smooth' });
            var first = fieldset.querySelector<HTMLInputElement>('input[name="void_reason"]');
            if (first) { first.focus({ preventScroll: true }); }
            var box = $('error_message_box');
            if (box) {
                box.innerHTML = '';
                var li = document.createElement('li');
                var label = document.createElement('label');
                label.className = 'has-error';
                label.textContent = form.getAttribute('data-void-pick') || '';
                li.appendChild(label);
                box.appendChild(li);
                box.hidden = false;
            }
            return;
        }
        var question = form.getAttribute('data-confirm-void');
        if (question && !window.confirm(question)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
    document.addEventListener('change', function (event) {
        if (event.target && (event.target as HTMLInputElement).name === 'void_reason') {
            var fieldset = (event.target as HTMLInputElement).closest('#rpos-sale-void');
            if (fieldset) { fieldset.classList.remove('rpos-void-attention'); }
        }
    });

    // ---------------------------------------------------------------- customer / employee boxes
    var listOf = function (input: HTMLInputElement | null) { return input ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null; };
    var items = function (list: Element | null): HTMLElement[] { return list ? Array.prototype.slice.call(list.querySelectorAll('.rpos-suggest-item')) : []; };
    var closeList = function (list: Element | null) {
        if (!list) { return; }
        list.innerHTML = '';
        var input = $(list.getAttribute('data-for')!);
        if (input) { input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    };
    var pick = function (input: HTMLInputElement, option: Element) {
        var hidden = $<HTMLInputElement>(input.getAttribute('data-rpos-pick')!);
        input.value = option.getAttribute('data-name')!;
        if (hidden) { hidden.value = option.getAttribute('data-value')!; }
        closeList(listOf(input));
        input.dispatchEvent(new Event('rpos-picked', { bubbles: true }));
    };

    document.addEventListener('input', function (event) {
        var input = event.target as HTMLInputElement;
        if (!input.matches || !input.matches('[data-rpos-pick]')) { return; }
        if (input.value.trim() === '') {
            var hidden = $<HTMLInputElement>(input.getAttribute('data-rpos-pick')!);
            if (hidden) { hidden.value = ''; }
            closeList(listOf(input));
        }
    });

    document.addEventListener('keydown', function (event) {
        var input = event.target as HTMLInputElement;
        if (!input.matches || !input.matches('[data-rpos-pick]')) { return; }
        var list = listOf(input);
        var all = items(list);
        if (all.length === 0) { return; }
        var current = all.findIndex(function (o) { return o.getAttribute('aria-selected') === 'true'; });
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
        if ((event.target as Element).closest && (event.target as Element).closest('#sales_edit_form .rpos-suggest-item')) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = (event.target as Element).closest ? (event.target as Element).closest('#sales_edit_form .rpos-suggest-item') : null;
        if (option) {
            var list = option.closest('.rpos-suggest');
            var input = list ? $<HTMLInputElement>(list.getAttribute('data-for')!) : null;
            if (input) { pick(input, option); }
            return;
        }
        document.querySelectorAll('#sales_edit_form .rpos-suggest').forEach(function (list) {
            if (!list.contains(event.target as Node | null)) { closeList(list); }
        });
    });

    // a late answer for a box that was emptied or left is dropped
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.closest || !target.closest('#sales_edit_form') || !target.classList.contains('rpos-suggest')) { return; }
        var input = $<HTMLInputElement>(target.getAttribute('data-for')!);
        if (!input || input.value.trim() === '' || document.activeElement !== input) { event.detail.shouldSwap = false; }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.classList || !target.classList.contains('rpos-suggest') || !target.closest('#sales_edit_form')) { return; }
        var input = $(target.getAttribute('data-for')!);
        if (input) { input.setAttribute('aria-expanded', items(target).length ? 'true' : 'false'); }
    });
})();
