/*
 * Office > Webhooks (#382, modules/webhooks): its browser part.
 * - The hook's form is three steps with Back / Next (every step shows without this script); Next opens the next step, Save is on
 *   the last; a step with an error opens first (the server says it in data-step). The mapping fields shown are the chosen action's.
 * - Copy (data-rpos-wh-copy="<id>"): the address, the secret and the curl example go to the clipboard (or are selected where the
 *   clipboard is refused).
 * - When a panel's request does not come back, the page says why above the panel: offline, the form expired (the CSRF token), no
 *   permission, or an error, with Try again / Reload (the words are the page's own data- attributes, in the person's language).
 * Chrome 99/109 (the Windows 7 cashier PCs) and old iPads: ES5, no :has().
 */
(function () {
    'use strict';

    // the document's listeners are put once, whatever number of times a swapped page runs this script
    if (document.documentElement.getAttribute('data-rpos-wh-bound')) { return; }
    document.documentElement.setAttribute('data-rpos-wh-bound', '1');

    var root = function () { return document.querySelector<HTMLElement>('[data-rpos-webhooks]'); };

    function toast(message: string) {
        if (window.rposToast && message) { window.rposToast(message, 'success'); }
    }

    // ---- Copy
    function copy(button: HTMLElement) {
        var source = document.getElementById(button.getAttribute('data-rpos-wh-copy') || '');
        if (!source) { return; }
        var text = source instanceof HTMLInputElement ? source.value : (source.textContent || '').trim();
        var done = function () { toast(button.getAttribute('data-rpos-wh-copied') || ''); };
        var fallback = function () {
            if (source instanceof HTMLInputElement) {
                source.focus();
                source.select();
            } else {
                var range = document.createRange();
                range.selectNodeContents(source!);
                var selection = window.getSelection();
                if (selection) { selection.removeAllRanges(); selection.addRange(range); }
            }
            try {
                if (document.execCommand('copy')) { done(); }
            } catch (e) { /* selected: the person copies it */ }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    }

    // ---- the form's steps
    function step(form: HTMLElement, n: number) {
        var steps = form.querySelectorAll<HTMLElement>('[data-rpos-wh-step]');
        var last = steps.length;
        n = Math.max(1, Math.min(last, n));
        form.setAttribute('data-step', String(n));
        Array.prototype.forEach.call(steps, function (fieldset: HTMLElement) {
            fieldset.hidden = Number(fieldset.getAttribute('data-rpos-wh-step')) !== n;
        });
        Array.prototype.forEach.call(form.querySelectorAll<HTMLElement>('[data-rpos-wh-dot]'), function (dot: HTMLElement) {
            var at = Number(dot.getAttribute('data-rpos-wh-dot'));
            dot.className = at === n ? 'is-on' : (at < n ? 'is-past' : '');
            if (at === n) { dot.setAttribute('aria-current', 'step'); } else { dot.removeAttribute('aria-current'); }
        });
        var back = form.querySelector<HTMLElement>('[data-rpos-wh-back]');
        var next = form.querySelector<HTMLElement>('[data-rpos-wh-next]');
        var save = form.querySelector<HTMLElement>('[data-rpos-wh-save]');
        if (back) { back.hidden = n === 1; }
        if (next) { next.hidden = n === last; }
        if (save) { save.hidden = n !== last; }
        var first = steps[n - 1] && steps[n - 1].querySelector<HTMLElement>('input:not([type=hidden]), select, textarea');
        if (first && form.getAttribute('data-rpos-wh-ready')) { first.focus(); }
    }

    function groups(form: HTMLElement) {
        var chosen = form.querySelector<HTMLInputElement>('input[name=action]:checked');
        Array.prototype.forEach.call(form.querySelectorAll<HTMLElement>('[data-rpos-wh-group]'), function (group: HTMLElement) {
            group.hidden = !chosen || group.getAttribute('data-rpos-wh-group') !== chosen.value;
        });
        Array.prototype.forEach.call(form.querySelectorAll<HTMLElement>('.rpos-wh-choice'), function (choice: HTMLElement) {
            var input = choice.querySelector<HTMLInputElement>('input[type=radio]');
            choice.classList.toggle('is-on', !!input && input.checked);
        });
    }

    function setupForm(page: ParentNode) {
        var form = page.querySelector<HTMLElement>('[data-rpos-wh-form]');
        if (!form || form.getAttribute('data-rpos-wh-setup')) { return; }
        form.setAttribute('data-rpos-wh-setup', '1');
        groups(form);
        step(form, Number(form.getAttribute('data-step')) || 1);
        form.setAttribute('data-rpos-wh-ready', '1');
    }

    document.addEventListener('click', function (event) {
        var target = event.target as Element | null;
        if (!target || !target.closest || !root()) { return; }
        var copyButton = target.closest<HTMLElement>('[data-rpos-wh-copy]');
        if (copyButton) { copy(copyButton); return; }
        var form = target.closest<HTMLElement>('[data-rpos-wh-form]');
        if (!form) { return; }
        var at = Number(form.getAttribute('data-step')) || 1;
        if (target.closest('[data-rpos-wh-next]')) { step(form, at + 1); }
        if (target.closest('[data-rpos-wh-back]')) { step(form, at - 1); }
    });

    document.addEventListener('change', function (event) {
        var target = event.target as Element | null;
        if (!target || !target.closest) { return; }
        var form = target.closest<HTMLElement>('[data-rpos-wh-form]');
        if (form && (target as HTMLInputElement).type === 'radio') { groups(form); }
    });

    // Enter in a field of an early step goes to the next step, never saves half a form
    document.addEventListener('keydown', function (event) {
        var target = event.target as Element | null;
        if (event.key !== 'Enter' || !target || !target.closest || (target as HTMLElement).tagName === 'TEXTAREA' || (target as HTMLElement).tagName === 'BUTTON') { return; }
        var form = target.closest<HTMLElement>('[data-rpos-wh-form]');
        if (!form) { return; }
        var save = form.querySelector<HTMLElement>('[data-rpos-wh-save]');
        if (save && save.hidden) {
            event.preventDefault();
            step(form, (Number(form.getAttribute('data-step')) || 1) + 1);
        }
    });

    // ---- the states a panel's request can end in
    function say(kind: 'offline' | 'expired' | 'denied' | 'error', retry?: () => void) {
        var page = root();
        var box = document.getElementById('rpos-webhooks-status');
        if (!page || !box) { return; }
        var banner = document.createElement('div');
        banner.className = 'rpos-wh-banner';
        banner.setAttribute('role', 'alert');
        banner.setAttribute('data-rpos-wh-state', kind);
        var words = document.createElement('span');
        words.textContent = page.getAttribute('data-' + kind) || '';
        banner.appendChild(words);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'tw-btn tw-btn-default tw-btn-sm';
        var icon = document.createElement('span');
        icon.className = 'glyphicon glyphicon-refresh-cw rpos-icon';
        icon.setAttribute('aria-hidden', 'true');
        button.appendChild(icon);
        button.appendChild(document.createTextNode(page.getAttribute(kind === 'expired' || kind === 'denied' ? 'data-reload' : 'data-retry') || ''));
        button.addEventListener('click', function () {
            if (kind === 'offline' && retry) { box!.textContent = ''; retry(); } else { window.location.reload(); }
        });
        box.textContent = '';
        banner.appendChild(button);
        box.appendChild(banner);
    }

    function clear() {
        var box = document.getElementById('rpos-webhooks-status');
        if (box) { box.textContent = ''; }
    }

    document.addEventListener('htmx:beforeRequest', function (event) {
        var elt = event.detail && event.detail.elt;
        if (elt && root() && root()!.contains(elt)) { clear(); }
    });
    document.addEventListener('htmx:sendError', function (event) {
        var elt = event.detail && event.detail.elt;
        if (!elt || !root() || !root()!.contains(elt)) { return; }
        say('offline', function () { (elt as HTMLElement).click(); });
    });
    document.addEventListener('htmx:responseError', function (event) {
        var elt = event.detail && event.detail.elt;
        var xhr = event.detail && event.detail.xhr;
        if (!elt || !root() || !root()!.contains(elt) || !xhr) { return; }
        if (xhr.status === 403 && /expired/i.test(xhr.responseText || '')) { say('expired'); }
        else if (xhr.status === 401 || xhr.status === 403) { say('denied'); }
        else { say('error'); }
    });
    document.addEventListener('htmx:afterSettle', function (event) {
        var target = event.detail && event.detail.target;
        if (target && target.id === 'rpos-webhooks-body') { setupForm(target); }
    });

    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(function (page) {
        setupForm(page);
    });
}());
