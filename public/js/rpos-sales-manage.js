/*
 * Daily Sales (modules/sales/views/manage.php), what RadOSPOS's views/sales/manage.php and form.php did with jQuery:
 * - Print (printdoc): the list on paper;
 * - the Update dialog's footer gets RadOSPOS's red Delete button (data-btn-delete on the row's link), or Restore for a
 *   deleted sale; it asks first, then posts the form with rpos_action delete / restore (public/js/rpos-dialog.js
 *   sends any footer action that way);
 * - the dialog's Customer and Employee boxes: HTMX fetches the suggestions as you type (300 ms); a pick puts the name
 *   in the box and the id in the hidden field; an emptied box clears it; arrows + Enter pick, Esc closes the list.
 * The shared list (public/js/rpos-table.js) and dialog (public/js/rpos-dialog.js) do the rest.
 */
(function () {
    'use strict';

    var $ = function (id) { return document.getElementById(id); };

    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('[data-rpos-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    // ---------------------------------------------------------------- the dialog's Delete / Restore
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (!target || target.id !== 'rpos-dialog-message') { return; }
        var elt = event.detail.requestConfig && event.detail.requestConfig.elt;
        var link = elt && elt.closest ? elt.closest('[data-rpos-dialog]') : null;
        var bar = $('rpos-dialog-buttons');
        if (!link || !bar) { return; }
        ['delete', 'restore'].forEach(function (name) {
            if (!link.hasAttribute('data-btn-' + name) || bar.querySelector('[data-rpos-dialog-action="' + name + '"]')) { return; }
            var b = document.createElement('button');
            b.type = 'button';
            b.className = name === 'delete' ? 'btn btn-danger' : 'btn btn-default';
            b.id = name;
            b.setAttribute('data-rpos-dialog-action', name);
            b.textContent = link.getAttribute('data-btn-' + name);
            bar.appendChild(b);
        });
    });

    // asked first (table_support.do_delete / do_restore confirmed); runs before the dialog's own click handler
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('#rpos-dialog-buttons [data-rpos-dialog-action="delete"], #rpos-dialog-buttons [data-rpos-dialog-action="restore"]') : null;
        if (!button) { return; }
        var form = document.querySelector('#rpos-dialog-message [data-rpos-sales-edit]');
        var question = form ? form.getAttribute('data-confirm-' + button.getAttribute('data-rpos-dialog-action')) : '';
        if (question && !window.confirm(question)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    // ---------------------------------------------------------------- customer / employee boxes
    var listOf = function (input) { return input ? document.querySelector('.rpos-suggest[data-for="' + input.id + '"]') : null; };
    var items = function (list) { return list ? Array.prototype.slice.call(list.querySelectorAll('.rpos-suggest-item')) : []; };
    var closeList = function (list) {
        if (!list) { return; }
        list.innerHTML = '';
        var input = $(list.getAttribute('data-for'));
        if (input) { input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    };
    var pick = function (input, option) {
        var hidden = $(input.getAttribute('data-rpos-pick'));
        input.value = option.getAttribute('data-name');
        if (hidden) { hidden.value = option.getAttribute('data-value'); }
        closeList(listOf(input));
        input.dispatchEvent(new Event('rpos-picked', { bubbles: true }));
    };

    document.addEventListener('input', function (event) {
        var input = event.target;
        if (!input.matches || !input.matches('[data-rpos-pick]')) { return; }
        if (input.value.trim() === '') {
            var hidden = $(input.getAttribute('data-rpos-pick'));
            if (hidden) { hidden.value = ''; }
            closeList(listOf(input));
        }
    });

    document.addEventListener('keydown', function (event) {
        var input = event.target;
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
        if (event.target.closest && event.target.closest('#sales_edit_form .rpos-suggest-item')) { event.preventDefault(); }
    });

    document.addEventListener('click', function (event) {
        var option = event.target.closest ? event.target.closest('#sales_edit_form .rpos-suggest-item') : null;
        if (option) {
            var list = option.closest('.rpos-suggest');
            var input = list ? $(list.getAttribute('data-for')) : null;
            if (input) { pick(input, option); }
            return;
        }
        document.querySelectorAll('#sales_edit_form .rpos-suggest').forEach(function (list) {
            if (!list.contains(event.target)) { closeList(list); }
        });
    });

    // a late answer for a box that was emptied or left is dropped
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.closest || !target.closest('#sales_edit_form') || !target.classList.contains('rpos-suggest')) { return; }
        var input = $(target.getAttribute('data-for'));
        if (!input || input.value.trim() === '' || document.activeElement !== input) { event.detail.shouldSwap = false; }
    });

    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail.target;
        if (!target || !target.classList || !target.classList.contains('rpos-suggest') || !target.closest('#sales_edit_form')) { return; }
        var input = $(target.getAttribute('data-for'));
        if (input) { input.setAttribute('aria-expanded', items(target).length ? 'true' : 'false'); }
    });
})();
