/*
 * The people screens' browser part (modules/customers, suppliers, employees), the lists and the forms:
 * - the Email button: on only while a ticked row has an email, then opens one mailto: with every ticked address;
 * - the dialog's tabs (Information / Stats / MailChimp, Information / Login / Permissions), Bootstrap's data-toggle="tab";
 * - the customer form: choosing a discount code puts its discount in the (read-only) discount box (SC, PWD, NAAC
 *   20.00, Solo Parent 10.00), blank puts 0.00, and a code's discount is a percentage (DECISIONS.md Q10); the tax code
 *   field fills its hidden id from the list;
 * - the permissions tab (#177): the job, the branches, the switches (below).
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
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(later);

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

    // ---------------------------------------------------------------- the permissions tab (#177)
    // the job ticks its switches; a switch that needs another follows it; a part's own branches follow its switch;
    // "A different branch per part" / "The same branch for everything"; the reports count; the job shown follows the
    // switches ("Other" for any other mix). The server checks every box again (Employee_rules::parse_grants).
    var tab = function (el) { return el && el.closest ? el.closest('[data-rpos-perms]') : null; };
    var isOn = function (root, id) {
        var box = root.querySelector('input[data-rpos-perm="' + id + '"]');
        return !!(box && box.checked);
    };
    var free = function (box) { return !box.hasAttribute('data-rpos-locked'); };
    var follow = function (root) {
        each(root.querySelectorAll('input[data-rpos-needs]'), function (box) {
            if (!free(box)) { return; }
            var on = isOn(root, box.getAttribute('data-rpos-needs'));
            box.disabled = !on;
            if (!on) { box.checked = false; }
        });
        var mode = root.querySelector('[data-rpos-branches-mode]');
        each(root.querySelectorAll('[data-rpos-part]'), function (part) {
            var live = isOn(root, part.getAttribute('data-rpos-part'));
            part.hidden = !live;
            each(part.querySelectorAll('input[type="checkbox"]'), function (box) {
                if (free(box)) { box.disabled = !live || !mode || mode.value !== 'parts'; }
            });
        });
        var count = root.querySelector('[data-rpos-reports-count]');
        if (count) {
            count.textContent = count.getAttribute('data-rpos-of').replace('{n}', String(root.querySelectorAll('input[data-rpos-report]:checked').length));
        }
    };
    var showRole = function (root, role) {
        each(root.querySelectorAll('input[name="perm_role"]'), function (radio) {
            radio.checked = radio.value === role;
            radio.closest('label').classList.toggle('is-on', radio.checked);
        });
        each(root.querySelectorAll('[data-rpos-role-help]'), function (help) {
            help.hidden = help.getAttribute('data-rpos-role-help') !== (role || 'none');
        });
    };
    var detect = function (root) {
        var now = [];
        each(root.querySelectorAll('input.rpos-perms-box:checked, input[data-rpos-report]:checked'), function (box) { now.push(box.value); });
        now = now.sort().join(' ');
        var found = 'custom';
        each(root.querySelectorAll('input[name="perm_role"][data-rpos-role-ids]'), function (radio) {
            if (found === 'custom' && JSON.parse(radio.getAttribute('data-rpos-role-ids')).sort().join(' ') === now) { found = radio.value; }
        });
        showRole(root, found);
    };
    var pick = function (root, radio) {
        if (!radio.hasAttribute('data-rpos-role-ids')) { showRole(root, radio.value); return; } // Other: as they are
        var want = JSON.parse(radio.getAttribute('data-rpos-role-ids'));
        each(root.querySelectorAll('input.rpos-perms-box, input[data-rpos-report]'), function (box) {
            if (!free(box)) { return; }
            box.disabled = false;
            box.checked = want.indexOf(box.value) !== -1;
        });
        follow(root);
        showRole(root, radio.value);
    };
    document.addEventListener('change', function (event) {
        var t = event.target;
        var root = tab(t);
        if (!root || !t.matches) { return; }
        if (t.name === 'perm_role') { pick(root, t); return; }
        if (!t.matches('input.rpos-perms-box, input[data-rpos-report]')) { return; }
        follow(root);
        // Reports turned on with no report picked: all of them, to take off what they don't need
        if (t.value === 'reports' && t.checked && !root.querySelector('input[data-rpos-report]:checked')) {
            each(root.querySelectorAll('input[data-rpos-report]'), function (box) { if (free(box)) { box.disabled = false; box.checked = true; } });
            follow(root);
        }
        detect(root);
    });
    document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('[data-rpos-branches-split], [data-rpos-branches-same]') : null;
        var root = tab(button);
        if (!root) { return; }
        var mode = root.querySelector('[data-rpos-branches-mode]');
        var all = root.querySelector('[data-rpos-branches-all]');
        var parts = root.querySelector('[data-rpos-branches-parts]');
        var picked = {};
        if (button.hasAttribute('data-rpos-branches-split')) {
            // each part starts with the branches picked for all
            each(all.querySelectorAll('input[data-rpos-branch]:checked'), function (box) { picked[box.value] = true; });
            each(parts.querySelectorAll('input[data-rpos-part-branch]'), function (box) { if (free(box)) { box.checked = !!picked[box.getAttribute('data-rpos-part-branch')]; } });
            each(all.querySelectorAll('input[data-rpos-branch]'), function (box) { box.disabled = true; });
            mode.value = 'parts';
        } else {
            // every branch any part that is on had, for all of them
            each(parts.querySelectorAll('[data-rpos-part]:not([hidden]) input[data-rpos-part-branch]:checked'), function (box) { picked[box.getAttribute('data-rpos-part-branch')] = true; });
            each(all.querySelectorAll('input[data-rpos-branch]'), function (box) { if (free(box)) { box.disabled = false; box.checked = !!picked[box.value]; } });
            mode.value = 'all';
        }
        all.hidden = mode.value === 'parts';
        parts.hidden = mode.value !== 'parts';
        follow(root);
    });
})();
