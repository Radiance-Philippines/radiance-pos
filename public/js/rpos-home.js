/*
 * The top bar's dialogs (modules/home: Profile, My Remittance, the Notice board), on every page; HTMX does the
 * requests, this only keeps the small browser behaviour RadOSPOS's views had:
 * - Profile: a tap on the language already in use does nothing (it is a "#" link);
 * - the Notice board: Enter in its search box only searches (the dialog would otherwise press its Close button);
 * - the notice form (modules/notices): the Employee / Location rows follow the category, as views/notices/form.php
 *   did (EMPLOYEE: pick employees; SYSTEM: "All", fixed; MEMO / UPDATE / WARNING: a location; none: neither),
 *   and the employee picker gets bootstrap-select's live search and Select All / Deselect All.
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
        var all = t.closest('[data-rpos-pick-all]');
        if (all) {
            event.preventDefault();
            var on = all.getAttribute('data-rpos-pick-all') === '1';
            var menu = all.closest('.dropdown-menu');
            Array.prototype.forEach.call(menu.querySelectorAll('li:not([hidden]) input[type="checkbox"]'), function (box) {
                if (box.checked !== on) {
                    box.checked = on;
                    box.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        }
    });

    // capture: before the dialog's own Enter handler (public/js/rpos-dialog.js), which presses the default button
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) { return; }
        var t = event.target;
        if (t && t.closest && (t.closest('[data-rpos-home="notice"] input') || t.closest('[data-rpos-pick-search]'))) {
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
            if (open) {
                var search = widget.querySelector('[data-rpos-pick-search]');
                if (search && !window.matchMedia('(pointer: coarse)').matches) { search.focus({ preventScroll: true }); }
            }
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

    var pickSearch = function (input) {
        var text = input.value.trim().toLowerCase();
        var menu = input.closest('.dropdown-menu');
        Array.prototype.forEach.call(menu.querySelectorAll('ul.inner > li'), function (li) {
            li.hidden = text !== '' && li.textContent.toLowerCase().indexOf(text) === -1;
        });
    };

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
    document.addEventListener('input', function (event) {
        var t = event.target;
        if (t && t.matches && t.matches('[data-rpos-pick-search]')) { pickSearch(t); }
    });
    document.addEventListener('htmx:load', function (event) { prepare(event.detail && event.detail.elt); });
    document.addEventListener('DOMContentLoaded', function () { prepare(document.body); });
})();
