/*
 * Orders to suppliers (modules/orders, #77, #78): Print on an order's page; on Start from Low stock, a group's tick
 * ticks or clears its lines, an unticked line is drawn faded, and Enter in a quantity box does not create the orders
 * (only the Create button does). HTMX redraws the lines when a setting changes; this file only listens on document,
 * so it keeps working across the swaps.
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('.rpos-order-page [data-print]')) {
            event.preventDefault();
            window.print();
        }
    });

    var groupOf = function (el) { return el.closest ? el.closest('.rpos-suggest-group') : null; };

    var sync = function (group) {
        if (!group) { return; }
        var boxes = Array.prototype.slice.call(group.querySelectorAll('input[name="pick[]"]'));
        boxes.forEach(function (box) {
            var row = box.closest('tr');
            if (row) { row.classList.toggle('rpos-suggest-off', !box.checked); }
        });
        var all = group.querySelector('[data-rpos-check-group]');
        if (all) {
            var on = boxes.filter(function (b) { return b.checked; }).length;
            all.checked = on > 0 && on === boxes.length;
            all.indeterminate = on > 0 && on < boxes.length;
        }
    };

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target.matches && target.matches('[data-rpos-check-group]')) {
            var group = groupOf(target);
            if (group) {
                group.querySelectorAll('input[name="pick[]"]').forEach(function (box) { box.checked = target.checked; });
                sync(group);
            }
        } else if (target.matches && target.matches('.rpos-suggest-group input[name="pick[]"]')) {
            sync(groupOf(target));
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target.matches && event.target.matches('#rpos-suggest-create input[type="text"]')) {
            event.preventDefault();
            event.target.blur();
        }
    });

    var drawn = function () { document.querySelectorAll('.rpos-suggest-group').forEach(sync); };
    document.addEventListener('DOMContentLoaded', drawn);
    document.addEventListener('htmx:afterSwap', drawn);
})();
