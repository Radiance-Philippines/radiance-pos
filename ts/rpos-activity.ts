/*
 * The activity log (#97, modules/activity_log): Print and CSV take what the list's toolbar shows (the dates, who, the
 * kind of action, the search): Print opens in a new tab, CSV downloads here. The list itself is modules/table's.
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var button = event.target && (event.target as Element).closest ? (event.target as Element).closest('[data-rpos-activity-open]') : null;
        if (!button) { return; }
        event.preventDefault();
        var form = document.querySelector<HTMLFormElement>('#activity-table [data-rpos-table-form]');
        // (the DOM lib leaves FormData out of URLSearchParams' init; the browser takes it as its [name, value] pairs)
        var params = form ? new URLSearchParams(new FormData(form) as unknown as string[][]) : new URLSearchParams();
        params.delete('daterangepicker');
        params.delete('limit');
        params.delete('offset');
        var url = new URL(button.getAttribute('data-rpos-activity-open') || '', window.location.href);
        // the page's own links only
        if (url.origin !== window.location.origin) { return; }
        url.search = params.toString();
        if (button.hasAttribute('data-rpos-activity-download')) {
            window.location.assign(url.href);
        } else {
            window.open(url.href, '_blank', 'noopener');
        }
    });
})();
