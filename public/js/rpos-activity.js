/*
 * The activity log (#97, modules/activity_log): Print and CSV take what the list's toolbar shows (the dates, who, the
 * kind of action, the search): Print opens in a new tab, CSV downloads here. The list itself is modules/table's.
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var button = event.target && event.target.closest ? event.target.closest('[data-rpos-activity-open]') : null;
        if (!button) { return; }
        event.preventDefault();
        var form = document.querySelector('#activity-table [data-rpos-table-form]');
        var params = form ? new URLSearchParams(new FormData(form)) : new URLSearchParams();
        params.delete('daterangepicker');
        params.delete('limit');
        params.delete('offset');
        var url = button.getAttribute('data-rpos-activity-open') + '?' + params.toString();
        if (button.hasAttribute('data-rpos-activity-download')) {
            window.location.href = url;
        } else {
            window.open(url, '_blank', 'noopener');
        }
    });
})();
