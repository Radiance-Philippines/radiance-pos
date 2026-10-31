/*
 * The top bar's dialogs (modules/home: Profile, My Remittance, the Notice board), on every page; HTMX does the
 * requests, this only keeps the small browser behaviour RadOSPOS's views had:
 * - Profile: a tap on the language already in use does nothing (it is a "#" link);
 * - the Notice board: Enter in its search box only searches (the dialog would otherwise press its Close button);
 * - the notice form (modules/notices): the Employee / Location rows follow the category, as views/notices/form.php
 *   did (EMPLOYEE: pick employees; SYSTEM: "All", fixed; MEMO / UPDATE / WARNING: a location; none: neither), and
 *   its employee picker opens, closes and names what is picked inside the dialog;
 * - Home's "For you" band (#179) goes when nothing is left in it.
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var t = event.target;
        if (!t || !t.closest) { return; }
        var language = t.closest('.radiance-profile-languages [data-language]');
        if (language && language.getAttribute('aria-pressed') === 'true') {
            event.preventDefault();
        }
    });

    // capture: before the dialog's own Enter handler (public/js/rpos-dialog.js), which presses the default button
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) { return; }
        var t = event.target;
        if (t && t.closest && t.closest('[data-rpos-home="notice"] input')) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);

    // ------------------------------------------------------------------ the notice form
    // views/notices/form.php handleCategoryChange: which rows show, and the location they hold
    var follow = function (form) {
        var category = form.querySelector('#category');
        if (!category) { return; }
        var value = category.value;
        var employees = form.querySelector('#employee_input_group');
        var locations = form.querySelector('#location_input_group');
        var location = form.querySelector('#stock_location');
        if (employees) { employees.classList.toggle('hidden', value !== 'EMPLOYEE'); }
        if (locations) { locations.classList.toggle('hidden', value === '' || value === 'EMPLOYEE'); }
        if (!location) { return; }
        if (value === '' || value === 'EMPLOYEE') {
            location.value = '';
            location.disabled = false;
        } else if (value === 'SYSTEM') {
            location.value = '-1';
            location.disabled = true;
        } else {
            location.value = location.getAttribute('data-rpos-stored') || '';
            location.disabled = false;
        }
    };

    // the employee picker (modules/table's multi-select) inside the dialog: open / close it and keep its label, as
    // the list toolbar's own script does for a list (rpos-table.js only handles those inside a list)
    var PICKER = '[data-rpos-notice-form] [data-rpos-multiselect]';
    var pickerLabel = function (widget) {
        var chosen = [];
        Array.prototype.forEach.call(widget.querySelectorAll('input[type="checkbox"]'), function (box) {
            var item = box.closest('li');
            if (item) { item.classList.toggle('selected', box.checked); }
            if (box.checked) { chosen.push(box.parentElement.textContent.trim()); }
        });
        var label = chosen.length === 0 ? widget.getAttribute('data-none') : (chosen.length === 1 ? chosen[0] : widget.getAttribute('data-count').replace('{0}', chosen.length));
        var text = widget.querySelector('.filter-option-inner-inner');
        var button = widget.querySelector('.dropdown-toggle');
        if (text) { text.textContent = label; }
        if (button) {
            button.title = label;
            button.classList.toggle('bs-placeholder', chosen.length === 0);
        }
    };
    var closePickers = function (except) {
        Array.prototype.forEach.call(document.querySelectorAll(PICKER + '.open'), function (widget) {
            if (widget !== except) {
                widget.classList.remove('open');
                var toggle = widget.querySelector('[data-toggle="dropdown"]');
                if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
            }
        });
    };
    document.addEventListener('click', function (event) {
        var t = event.target;
        if (!t || !t.closest) { return; }
        var toggle = t.closest(PICKER + ' [data-toggle="dropdown"]');
        if (toggle) {
            event.preventDefault();
            var widget = toggle.closest('[data-rpos-multiselect]');
            var open = !widget.classList.contains('open');
            closePickers(widget);
            widget.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!t.closest(PICKER + ' .dropdown-menu')) { closePickers(null); }
    });
    document.addEventListener('change', function (event) {
        var widget = event.target && event.target.closest ? event.target.closest(PICKER) : null;
        if (widget) { pickerLabel(widget); }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && document.querySelector(PICKER + '.open')) {
            event.preventDefault();
            event.stopPropagation();
            closePickers(null);
        }
    }, true);

    var prepare = function (root) {
        if (!root || !root.querySelectorAll) { return; }
        var forms = root.matches && root.matches('[data-rpos-notice-form]') ? [root] : root.querySelectorAll('[data-rpos-notice-form]');
        Array.prototype.forEach.call(forms, follow);
    };

    document.addEventListener('change', function (event) {
        var t = event.target;
        if (t && t.id === 'category' && t.closest && t.closest('[data-rpos-notice-form]')) {
            follow(t.closest('[data-rpos-notice-form]'));
        }
    });
    // the form coming back with its errors: htmx would give the new rows that have an id (#employee_input_group,
    // #location_input_group) the old rows' classes until it settles, so the floating labels (rpos-float.js) would be
    // laid out on those and lose them afterwards; the old rows drop their ids first
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (target && target.matches && target.matches('[data-rpos-notice-form]')) {
            Array.prototype.forEach.call(target.querySelectorAll('.form-group[id]'), function (row) { row.removeAttribute('id'); });
        }
    });
    document.addEventListener('htmx:load', function (event) { prepare(event.detail && event.detail.elt); });
    document.addEventListener('DOMContentLoaded', function () { prepare(document.body); });

    // ------------------------------------------------------------------ Home's "For you" band (#179)
    // It goes when nothing is left in it: the setup list came back empty (all set up), the promos were put away
    // ("Hide for now" swaps the card for nothing), Home's tutorials were hidden on this device (rpos-tutorials.js)
    var band = function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-home-foryou]'), function (rail) {
            var cards = rail.querySelector('.rpos-home-foryou-cards');
            var tutorials = rail.querySelector('[data-rpos-tutorials-offer]');
            var some = !!cards && cards.children.length > 0;
            if (cards) { cards.hidden = !some; }
            rail.hidden = !some && (!tutorials || tutorials.hidden);
        });
    };
    var watch = function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-home-foryou] .rpos-home-foryou-cards'), function (cards) {
            if ('MutationObserver' in window) { new MutationObserver(band).observe(cards, { childList: true }); }
        });
        // after rpos-tutorials.js has shown or kept hidden the tutorials (its own DOMContentLoaded comes after this one)
        setTimeout(band, 0);
    };
    document.addEventListener('click', function (event) {
        if (event.target && event.target.closest && event.target.closest('[data-rpos-home-foryou] [data-rpos-tutorials-hide]')) { setTimeout(band, 0); }
    });
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', watch); } else { watch(); }
})();
