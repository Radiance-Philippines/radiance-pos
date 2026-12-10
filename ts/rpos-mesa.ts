/*
 * Settings > Table (Mesa)'s list states (#392, T2; modules/config views/table.php): what the list says when it is slow, fails
 * or the device is offline, in the page's own words (data-error, data-offline, data-slow, data-retry on [data-rpos-mesa-list]).
 * - slow: the skeleton the list already shows stays, and after SLOW_MS a line "Still loading." says it is working;
 * - error: a request of the list (its rows, a row's Archive) that fails says so with "Try again", which asks the list for
 *   its rows again with the filters it has; the form keeps what was typed (a dialog's own errors are the dialog's);
 * - offline: a line says so and the buttons that write are disabled until the device is back online (the rows then load
 *   again). ES2015 style, no dependencies (the cashier PCs run Chrome 99 to 109).
 */
(function () {
    var SLOW_MS = 4000;
    var slowTimer = 0;

    function box(): HTMLElement | null {
        return document.querySelector<HTMLElement>('[data-rpos-mesa-state]');
    }

    function holder(): HTMLElement | null {
        return document.querySelector<HTMLElement>('[data-rpos-mesa-list]');
    }

    /** Whether an htmx event is about the Mesa list (its form, its rows, a button inside it) */
    function mine(event: Event): boolean {
        var target = event.target as Element | null;
        return !!(target && target.closest && target.closest('[data-rpos-mesa-list]'));
    }

    function say(kind: 'slow' | 'error' | 'offline', retry: boolean) {
        var el = box();
        var list = holder();
        if (!el || !list) { return; }
        el.className = 'rpos-mesa-state is-' + kind;
        el.textContent = '';
        var text = document.createElement('span');
        text.textContent = list.getAttribute('data-' + kind) || '';
        el.appendChild(text);
        if (retry) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'tw-btn tw-btn-default tw-btn-sm';
            var icon = document.createElement('span');
            icon.className = 'glyphicon glyphicon-rotate-ccw rpos-icon';
            icon.setAttribute('aria-hidden', 'true');
            button.appendChild(icon);
            button.appendChild(document.createTextNode(list.getAttribute('data-retry') || ''));
            button.addEventListener('click', function () { reload(); });
            el.appendChild(button);
        }
        el.hidden = false;
    }

    function clear() {
        var el = box();
        if (el) { el.hidden = true; el.textContent = ''; }
    }

    /** The list's rows again, with the filters in its form (its own rpos-table-refresh) */
    function reload() {
        clear();
        document.body.dispatchEvent(new CustomEvent('rpos-table-refresh', { detail: { table: 'mesa' } }));
    }

    function section(): HTMLElement | null {
        return document.getElementById('rpos-mesa');
    }

    /** Offline: the line, and every button that writes is off until the device is back */
    function network() {
        var s = section();
        if (!s) { return; }
        var off = navigator.onLine === false;
        s.classList.toggle('is-offline', off);
        var writers = s.querySelectorAll<HTMLButtonElement>('button[hx-post], .rpos-mesa-area-actions button, .rpos-mesa-bulk button');
        Array.prototype.forEach.call(writers, function (b: HTMLButtonElement) {
            if (off) {
                if (!b.disabled) { b.disabled = true; b.setAttribute('data-rpos-mesa-offline', '1'); }
            } else if (b.getAttribute('data-rpos-mesa-offline') === '1') {
                b.disabled = false;
                b.removeAttribute('data-rpos-mesa-offline');
            }
        });
        if (off) {
            say('offline', false);
        } else {
            var el = box();
            if (el && el.classList.contains('is-offline')) { reload(); }
        }
    }

    document.addEventListener('htmx:beforeRequest', function (event) {
        if (!mine(event)) { return; }
        window.clearTimeout(slowTimer);
        slowTimer = window.setTimeout(function () { say('slow', false); }, SLOW_MS);
    });
    document.addEventListener('htmx:afterRequest', function (event) {
        if (!mine(event)) { return; }
        window.clearTimeout(slowTimer);
        var el = box();
        if (el && el.classList.contains('is-slow')) { clear(); }
    });
    var failed = function (event: Event) {
        if (!mine(event)) { return; }
        window.clearTimeout(slowTimer);
        say(navigator.onLine === false ? 'offline' : 'error', navigator.onLine !== false);
    };
    document.addEventListener('htmx:responseError', failed);
    document.addEventListener('htmx:sendError', failed);
    // the switch answers with the whole card out of band: its list is new, so the list's own set-up (phone cards, selection,
    // sticky header: ts/rpos-table.ts, which sets a list up when one of its requests settles) is asked for by that same event
    document.addEventListener('htmx:oobAfterSwap', function (event) {
        var target = event.target as Element | null;
        var list = target && target.querySelector ? target.querySelector('[data-rpos-table]') : null;
        if (list) { list.dispatchEvent(new CustomEvent('htmx:afterSettle', { bubbles: true })); }
    });
    document.addEventListener('htmx:afterSettle', function () { network(); });
    window.addEventListener('online', network);
    window.addEventListener('offline', network);
    (window.rposPage || function (fn: (root: Document) => void) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(network);
})();
