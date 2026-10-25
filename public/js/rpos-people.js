/*
 * The people screens' browser part (modules/customers, suppliers, employees), what RadOSPOS did with jQuery in
 * views/people/manage.php and the forms:
 * - the Email button: on only while a ticked row has an email, then opens one mailto: with every ticked address;
 * - the dialog's tabs (Information / Stats / MailChimp, Information / Login / Permissions), Bootstrap's data-toggle="tab";
 * - the customer form: choosing a discount code puts its discount in the (read-only) discount box (SC, PWD, NAAC
 *   20.00, Solo Parent 10.00), blank puts 0.00, and a code's discount is a percentage (DECISIONS.md Q10); the tax code
 *   field fills its hidden id from the list;
 * - the permissions list: a module's menu group and its sub-permissions follow the module's box (unticked: disabled
 *   and cleared).
 * Everything is delegated from document, so forms HTMX swaps into the dialog need nothing more.
 */
(function () {
    'use strict';

    var each = function (list, fn) { Array.prototype.forEach.call(list || [], fn); };

    // ---------------------------------------------------------------- Email
    var emailButtons = function () {
        each(document.querySelectorAll('[data-rpos-email]'), function (button) {
            var table = document.querySelector(button.getAttribute('data-rpos-email'));
            button.disabled = !table || table.querySelectorAll('tbody tr.selected a[href^="mailto:"]').length === 0;
        });
    };
    var later = function () { setTimeout(emailButtons, 0); };
    document.addEventListener('change', later);
    document.addEventListener('click', later);
    document.addEventListener('htmx:afterSettle', later);
    document.addEventListener('DOMContentLoaded', later);

    document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('[data-rpos-email]') : null;
        if (!button || button.disabled) { return; }
        var table = document.querySelector(button.getAttribute('data-rpos-email'));
        if (!table) { return; }
        var recipients = [];
        each(table.querySelectorAll('tbody tr.selected a[href^="mailto:"]'), function (link) {
            recipients.push(link.getAttribute('href').replace(/^mailto:/, ''));
        });
        if (recipients.length) { window.location.href = 'mailto:' + recipients.join(','); }
    });

    // ---------------------------------------------------------------- tabs in the dialog
    document.addEventListener('click', function (event) {
        var link = event.target && event.target.closest ? event.target.closest('.tw-tabs a[data-toggle="tab"]') : null;
        if (!link) { return; }
        event.preventDefault();
        var tabs = link.closest('.tw-tabs');
        var target = document.querySelector(link.getAttribute('href'));
        if (!tabs || !target) { return; }
        each(tabs.querySelectorAll(':scope > li'), function (li) {
            var on = li === link.parentNode;
            li.classList.toggle('active', on);
            var a = li.querySelector('a');
            if (a) { a.setAttribute('aria-selected', on ? 'true' : 'false'); }
        });
        each(target.parentNode.querySelectorAll(':scope > .tab-pane'), function (pane) {
            var on = pane === target;
            pane.classList.toggle('active', on);
            pane.classList.toggle('in', on);
        });
    });

    // a form sent back with a problem opens on the tab that holds the first field to fix
    var showErrorTab = function (root) {
        var field = root.querySelector && root.querySelector('.tab-pane .has-error');
        if (!field) { return; }
        var pane = field.closest('.tab-pane');
        var link = pane && root.querySelector('.tw-tabs a[href="#' + pane.id + '"]');
        if (link && !pane.classList.contains('active')) { link.click(); }
    };
    document.addEventListener('htmx:load', function (event) {
        var el = event.detail && event.detail.elt;
        if (el && el.closest && el.closest('#rpos-dialog-message')) { showErrorTab(el); }
    });
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (target && target.id === 'rpos-dialog-message') { showErrorTab(target); }
    });

    // ---------------------------------------------------------------- the customer form
    var discountCode = function (select) {
        var form = select.form;
        if (!form) { return; }
        var discount = form.querySelector('#discount');
        var option = select.options[select.selectedIndex];
        // the code's own discount, as the server keeps it (SC, PWD, NAAC 20.00, Solo Parent 10.00, none 0.00)
        if (discount) { discount.value = (option && option.getAttribute('data-rpos-discount')) || '0.00'; }
        var fixed = form.querySelector('input[name="discount_type"][value="1"]');
        var percent = form.querySelector('input[name="discount_type"][value="0"]');
        if (fixed && percent) {
            var locked = select.value !== '';
            if (locked) { percent.checked = true; }
            fixed.disabled = locked;
        }
    };
    document.addEventListener('change', function (event) {
        var t = event.target;
        if (!t || !t.matches) { return; }
        if (t.matches('#customer_form #discount_code')) { discountCode(t); }
        if (t.matches('#customer_form #sales_tax_code_name')) {
            var hidden = t.form.querySelector('input[name="sales_tax_code_id"]');
            var list = document.getElementById(t.getAttribute('list'));
            if (!hidden) { return; }
            if (t.value === '') { hidden.value = ''; return; }
            each(list ? list.options : [], function (option) {
                if (option.value === t.value) { hidden.value = option.getAttribute('data-id'); }
            });
        }
    });

    // ---------------------------------------------------------------- the permissions list
    var followModule = function (box) {
        var item = box.closest('li');
        if (!item) { return; }
        each(item.querySelectorAll('select[data-rpos-menu-group], ul input[type="checkbox"]'), function (field) {
            if (field.hasAttribute('data-rpos-locked')) { return; }
            field.disabled = !box.checked;
            if (!box.checked && field.type === 'checkbox') { field.checked = false; }
        });
    };
    document.addEventListener('change', function (event) {
        var t = event.target;
        if (t && t.matches && t.matches('#permission_list input.module')) { followModule(t); }
    });
})();
