/*
 * The top bar's dialogs (modules/home: Profile, My Remittance, the Notice board), on every page; HTMX does the
 * requests, this only keeps the small browser behaviour:
 * - Profile: a tap on the language already in use does nothing (it is a "#" link);
 * - the Notice board: Enter in its search box only searches (the dialog would otherwise press its Close button);
 * - the notice form (modules/notices): the Employee / Location rows follow the category (EMPLOYEE: pick employees;
 *   SYSTEM: "All", fixed; MEMO / UPDATE / WARNING: a location; none: neither), and its employee picker opens, closes
 *   and names what is picked inside the dialog;
 * - Home's "For you" band (#179) goes when nothing is left in it.
 */
// replace with a number for the text: the count is made its text
interface CountText {
    replace(searchValue: string, replaceValue: string | number): string;
}

(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var t = event.target as Element | null;
        if (!t || !t.closest) { return; }
        var language = t.closest('.radiance-profile-languages [data-language]');
        if (language && language.getAttribute('aria-pressed') === 'true') {
            event.preventDefault();
        }
    });

    // capture: before the dialog's own Enter handler (public/js/rpos-dialog.js), which presses the default button
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) { return; }
        var t = event.target as Element | null;
        if (t && t.closest && t.closest('[data-rpos-home="notice"] input')) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);

    // ------------------------------------------------------------------ the notice form
    // the category decides which rows show, and the location they hold
    var follow = function (form: Element) {
        var category = form.querySelector<HTMLSelectElement>('#category');
        if (!category) { return; }
        var value = category.value;
        var employees = form.querySelector('#employee_input_group');
        var locations = form.querySelector('#location_input_group');
        var location = form.querySelector<HTMLSelectElement>('#stock_location');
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
    var pickerLabel = function (widget: Element) {
        var chosen: string[] = [];
        Array.prototype.forEach.call(widget.querySelectorAll('input[type="checkbox"]'), function (box: HTMLInputElement) {
            var item = box.closest('li');
            if (item) { item.classList.toggle('selected', box.checked); }
            if (box.checked) { chosen.push(box.parentElement!.textContent.trim()); }
        });
        var label = chosen.length === 0 ? widget.getAttribute('data-none')! : (chosen.length === 1 ? chosen[0] : (widget.getAttribute('data-count')! as CountText).replace('{0}', chosen.length));
        var text = widget.querySelector('.filter-option-inner-inner');
        var button = widget.querySelector<HTMLElement>('.dropdown-toggle');
        if (text) { text.textContent = label; }
        if (button) {
            button.title = label;
            button.classList.toggle('bs-placeholder', chosen.length === 0);
        }
    };
    var closePickers = function (except: Element | null) {
        Array.prototype.forEach.call(document.querySelectorAll(PICKER + '.open'), function (widget: Element) {
            if (widget !== except) {
                widget.classList.remove('open');
                var toggle = widget.querySelector('[data-toggle="dropdown"]');
                if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
            }
        });
    };
    document.addEventListener('click', function (event) {
        var t = event.target as Element | null;
        if (!t || !t.closest) { return; }
        var toggle = t.closest(PICKER + ' [data-toggle="dropdown"]');
        if (toggle) {
            event.preventDefault();
            var widget = toggle.closest('[data-rpos-multiselect]')!;
            var open = !widget.classList.contains('open');
            closePickers(widget);
            widget.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!t.closest(PICKER + ' .dropdown-menu')) { closePickers(null); }
    });
    document.addEventListener('change', function (event) {
        var widget = event.target && (event.target as Element).closest ? (event.target as Element).closest(PICKER) : null;
        if (widget) { pickerLabel(widget); }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && document.querySelector(PICKER + '.open')) {
            event.preventDefault();
            event.stopPropagation();
            closePickers(null);
        }
    }, true);

    var prepare = function (root: Element) {
        if (!root || !root.querySelectorAll) { return; }
        var forms = root.matches && root.matches('[data-rpos-notice-form]') ? [root] : root.querySelectorAll('[data-rpos-notice-form]');
        Array.prototype.forEach.call(forms, follow);
    };

    document.addEventListener('change', function (event) {
        var t = event.target as Element | null;
        if (t && t.id === 'category' && t.closest && t.closest('[data-rpos-notice-form]')) {
            follow(t.closest('[data-rpos-notice-form]')!);
        }
    });
    // the form coming back with its errors: htmx would give the new rows that have an id (#employee_input_group,
    // #location_input_group) the old rows' classes until it settles, so the floating labels (rpos-float.js) would be
    // laid out on those and lose them afterwards; the old rows drop their ids first
    document.addEventListener('htmx:beforeSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (target && target.matches && target.matches('[data-rpos-notice-form]')) {
            Array.prototype.forEach.call(target.querySelectorAll('.form-group[id]'), function (row: Element) { row.removeAttribute('id'); });
        }
    });
    document.addEventListener('htmx:load', function (event) { prepare(event.detail && event.detail.elt); });
    document.addEventListener('DOMContentLoaded', function () { prepare(document.body); });

    // ------------------------------------------------------------------ Home's "For you" band (#179)
    // It goes when nothing is left in it: the setup list came back empty (all set up), the promos were put away
    // ("Hide for now" swaps the card for nothing), Home's tutorials were hidden on this device (rpos-tutorials.js)
    var band = function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-home-foryou]'), function (rail: HTMLElement) {
            var cards = rail.querySelector<HTMLElement>('.rpos-home-foryou-cards');
            var tutorials = rail.querySelector<HTMLElement>('[data-rpos-tutorials-offer]');
            var some = !!cards && cards.children.length > 0;
            if (cards) { cards.hidden = !some; }
            rail.hidden = !some && (!tutorials || tutorials.hidden);
        });
    };
    var watch = function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-home-foryou] .rpos-home-foryou-cards'), function (cards: Element) {
            if ('MutationObserver' in window) { new MutationObserver(band).observe(cards, { childList: true }); }
        });
        // after rpos-tutorials.js has shown or kept hidden the tutorials (its own DOMContentLoaded comes after this one)
        setTimeout(band, 0);
    };
    document.addEventListener('click', function (event) {
        if (event.target && (event.target as Element).closest && (event.target as Element).closest('[data-rpos-home-foryou] [data-rpos-tutorials-hide]')) { setTimeout(band, 0); }
    });
    // now and on every page swapped in (#222, public/js/rpos-boost.js)
    window.rposPage(watch);
})();
