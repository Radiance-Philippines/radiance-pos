/*
 * Items > Categories (#99): the filter over the categories (by name, as typed), and the count of those shown. The
 * switches themselves are HTMX posts (modules/items/views/categories_row.php); a row they bring back keeps the filter.
 */
(function () {
    'use strict';

    function apply(input: HTMLInputElement) {
        var term = input.value.trim().toLowerCase();
        var rows = document.querySelectorAll<HTMLElement>('#rpos-cover-rows .rpos-cover-row');
        var shown = 0;
        rows.forEach(function (row) {
            var match = term === '' || (row.getAttribute('data-rpos-cover-name') || '').indexOf(term) !== -1;
            row.hidden = !match;
            if (match) {
                shown++;
            }
        });
        var nothing = document.querySelector<HTMLElement>('[data-rpos-cover-nothing]');
        if (nothing) {
            nothing.hidden = shown > 0 || rows.length === 0;
        }
    }

    document.addEventListener('input', function (e) {
        if (e.target && (e.target as Element).matches && (e.target as Element).matches('[data-rpos-cover-filter]')) {
            apply(e.target as HTMLInputElement);
        }
    });
    document.addEventListener('htmx:afterSwap', function () {
        var input = document.querySelector<HTMLInputElement>('[data-rpos-cover-filter]');
        if (input && input.value !== '') {
            apply(input);
        }
    });
})();
