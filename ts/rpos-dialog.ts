/*
 * The record dialog and the toasts (modules/table/views/dialog.php), with HTMX doing the loading:
 * - a [data-rpos-dialog] link or button GETs its form into #rpos-dialog-message; the dialog then slides in from the
 *   right (CSS: .modal-dlg.in), titled with the link's title, its footer buttons from the link's data-btn-* attributes
 *   (submit, new; none = Close), as bootstrap3-dialog drew them;
 * - Submit / New post the form in the dialog (New saves and keeps the dialog open for the next item); Enter in a
 *   field presses the default button (New in a "New ..." dialog, else Submit);
 * - the server answers "rpos-dialog-close" (HX-Trigger) to close it, "rpos-toast" to show a message at the top centre
 *   (Sinag says it: public/js/rpos-toast.js, the one toast system, #108);
 * - Esc, the x, or a click beside the panel close it; focus goes back to what opened it;
 * - nothing is focused when it opens (bootstrap3-dialog focuses the dialog itself, never a field): the focus waits on
 *   the title, so a phone keeps its keyboard down and a cashier's next key goes nowhere unexpected;
 * - it opens AT ONCE on the click with "Loading…" in it, as bootstrap3-dialog did (BootstrapDialog.show with a
 *   message that loads), and a load that fails says so inside it;
 * - it is a page of its own in the browser's history: Back (a phone's back button too) closes it, and the address
 *   carries ?rpos_open=<its address> while it is open, so a refresh opens it again; a page opened with ?rpos_open
 *   (public/boot.php sends a dialog's address opened as a page there) opens that dialog over itself (owner,
 *   2026-10-24: "when a url for example notice i refresh it the modal doesn't open", "modal doesn't feel modal");
 * - small form helpers: the picture preview / remove, removing an attribute field, a location's quantity;
 * - a form in steps sets the footer's buttons of the step it is on ([data-rpos-dialog-buttons], footer(); a form that
 *   changes step in the browser calls window.rposDialogFooter() again, and may take a button for itself by cancelling
 *   the form's "rpos-dialog-action" event).
 * The dialog is moved to the end of <body> (bootstrap3-dialog appends its modal there), outside the page's .wrapper,
 * so the page's own rules (".wrapper .tw-form-group" on tablets and phones, ...) do not reach the form inside (the
 * toasts move themselves, rpos-toast.js).
 */
(function () {
    'use strict';
    // a footer button: the link's data-btn-* (setup) or one of a form's [data-rpos-dialog-buttons] (footer)
    interface FooterButton { id: string; label?: string; icon?: string; css?: string }
    // what remember() keeps of a dialog's link (sessionStorage), for reopen()
    interface SavedDialog { title?: string; btn?: Record<string, string>; wide?: boolean; loading?: string; width?: string }

    var dialog = function () { return document.getElementById('rpos-dialog') as HTMLDialogElement | null; };
    var opener: HTMLElement | null = null;
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    var closing: number | null = null;

    var lift = function () {
        var el = document.getElementById('rpos-dialog');
        if (el && el.parentNode !== document.body) { document.body.appendChild(el); }
    };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', lift); } else { lift(); }

    var buttonSpecs = function (link: Element) {
        var specs: Required<FooterButton>[] = [];
        if (link.hasAttribute('data-btn-submit')) { specs.push({ id: 'submit', label: link.getAttribute('data-btn-submit')!, css: 'btn btn-primary', icon: 'ok' }); }
        if (link.hasAttribute('data-btn-new')) { specs.push({ id: 'new', label: link.getAttribute('data-btn-new')!, css: 'btn btn-default', icon: 'plus' }); }
        if (specs.length === 0) { specs.push({ id: 'close', label: dialog()!.getAttribute('data-close-label') || 'Close', css: 'btn btn-primary', icon: 'remove' }); }
        return specs;
    };

    // a footer button: its leading icon (#179: every button carries one, public/css/rpos-icons.css), then its words
    var labelled = function <T extends HTMLElement>(button: T, icon: string, label: string): T {
        var glyph = document.createElement('span');
        glyph.className = 'glyphicon glyphicon-' + icon + ' rpos-icon';
        glyph.setAttribute('aria-hidden', 'true');
        button.textContent = '';
        button.appendChild(glyph);
        button.appendChild(document.createTextNode(label));
        return button;
    };
    window.rpos_button_label = labelled;

    var setup = function (link: Element) {
        var d = dialog()!;
        document.getElementById('rpos-dialog-title')!.textContent = link.getAttribute('title') || '';
        var bar = document.getElementById('rpos-dialog-buttons')!;
        bar.innerHTML = '';
        buttonSpecs(link).forEach(function (spec) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = spec.css;
            b.id = spec.id;
            b.setAttribute('data-rpos-dialog-action', spec.id);
            labelled(b, spec.icon, spec.label);
            bar.appendChild(b);
        });
        d.classList.toggle('modal-dlg-wide', link.classList.contains('modal-dlg-wide'));
        // as wide as its content will make it, from the start (data-rpos-dialog-width: Suspended's 750 px)
        var width = parseInt(link.getAttribute('data-rpos-dialog-width') || '', 10);
        d.classList.toggle('rpos-dialog-sized', width > 0);
        if (width > 0) { d.style.setProperty('--rpos-dialog-width', width + 'px'); } else { d.style.removeProperty('--rpos-dialog-width'); }
    };

    var show = function () {
        var d = dialog()!;
        if (closing) { clearTimeout(closing); closing = null; }
        if (!d.open) {
            lift();
            d.style.display = 'block';
            d.showModal();
            document.body.classList.add('modal-open');
            requestAnimationFrame(function () { requestAnimationFrame(function () { d.classList.add('in'); }); });
            // a toast already showing stays above the dialog, beside its panel (rpos-toast.js)
            if (window.rposToast && window.rposToast.raise) { window.rposToast.raise(); }
        }
        // no field is focused; the title (tabindex -1, autofocus) holds the focus
        var title = document.getElementById('rpos-dialog-title');
        if (title && d.contains(document.activeElement) === false) { title.focus({ preventScroll: true }); }
    };

    var close = function (fromHistory?: boolean) {
        var d = dialog();
        if (!d || !d.open) { return; }
        if (fromHistory !== true) { leaveHistory(); }
        // a tutorial's video (Sinag's voice, #145) or any sound in it stops at once, not after the panel's fade
        d.querySelectorAll<HTMLMediaElement>('video, audio').forEach(function (m) { try { m.pause(); } catch (e) {} });
        d.classList.remove('in');
        var done = function () {
            closing = null;
            d!.close();
            d!.style.display = '';
            document.body.classList.remove('modal-open');
            document.getElementById('rpos-dialog-message')!.innerHTML = '';
            if (opener && document.contains(opener)) { opener.focus({ preventScroll: true }); }
            opener = null;
        };
        // the panel slides out in 220 ms (rpos-motion.css, #221: a fifth quicker than it came in), then it closes
        closing = setTimeout(done, reduced.matches ? 0 : 240);
    };

    // ---------------------------------------------------------------- history: Back closes it, a refresh reopens it
    var OPEN = 'rpos_open';
    var pushed = false;
    var shop = function () { return location.pathname.split('/').filter(Boolean)[0] || ''; };
    // a dialog's address relative to the shop: "https://…/pgt/home/notice?x" -> "home/notice?x"
    var addressOf = function (link: Element) {
        var a = document.createElement('a');
        a.href = link.getAttribute('hx-get') || link.getAttribute('href') || '';
        return a.pathname.replace(new RegExp('^/' + shop() + '/'), '') + (a.search || '');
    };
    var withOpen = function (address: string) {
        var url = new URL(location.href);
        if (address) { url.searchParams.set(OPEN, address); } else { url.searchParams.delete(OPEN); }
        return url.pathname + url.search + url.hash;
    };
    var remember = function (link: Element, address: string) {
        try {
            var specs: Record<string, string> = {};
            Array.prototype.forEach.call(link.attributes, function (at: Attr) { if (/^data-btn-/.test(at.name)) { specs[at.name] = at.value; } });
            sessionStorage.setItem('rpos-dialog:' + address, JSON.stringify({ title: link.getAttribute('title') || '', btn: specs, wide: link.classList.contains('modal-dlg-wide'), loading: link.getAttribute('data-rpos-loading') || '', width: link.getAttribute('data-rpos-dialog-width') || '' }));
        } catch (e) {}
    };
    // a new entry for the dialog, so Back closes it; but only on a page of its own: over an HTMX history entry (a
    // Settings tab) Back would make HTMX redraw that page from its cache, so there the address is only rewritten
    var enterHistory = function (link: Element) {
        var address = addressOf(link);
        if (!address) { return; }
        remember(link, address);
        var state: { rposDialog?: string; htmx?: boolean } = history.state || {};
        if (pushed || state.rposDialog || state.htmx) {
            history.replaceState(Object.assign({}, state, { rposDialog: address }), '', withOpen(address));
        } else {
            history.pushState({ rposDialog: address }, '', withOpen(address));
            pushed = true;
        }
    };
    var leaveHistory = function () {
        if (pushed && history.state && history.state.rposDialog) {
            pushed = false;
            history.back();
            return;
        }
        pushed = false;
        var state: { rposDialog?: string } = Object.assign({}, history.state || {});
        delete state.rposDialog;
        history.replaceState(Object.keys(state).length ? state : null, '', withOpen(''));
    };
    // Back (or a phone's back button) while it is open: it closes, as a modal does
    window.addEventListener('popstate', function () {
        var d = dialog();
        if (d && d.open && !(history.state && history.state.rposDialog)) { pushed = false; close(true); }
    });

    // a page opened with ?rpos_open=<address> (a refresh of an open dialog, or a dialog's address opened as a page):
    // that dialog over it, through its own link when the page has one (its title and buttons), else a stand-in
    var reopen = function () {
        var address = new URL(location.href).searchParams.get(OPEN);
        if (!address || !window.htmx) { return; }
        var found: HTMLElement | null = null;
        Array.prototype.forEach.call(document.querySelectorAll('[data-rpos-dialog][hx-get]'), function (link: HTMLElement) {
            if (!found && addressOf(link) === address) { found = link; }
        });
        if (!found) {
            var saved: SavedDialog = {};
            try { saved = JSON.parse(sessionStorage.getItem('rpos-dialog:' + address) || '{}'); } catch (e) {}
            found = document.createElement('button');
            (found as HTMLButtonElement).type = 'button';
            found.hidden = true;
            found.setAttribute('data-rpos-dialog', '');
            found.setAttribute('title', saved.title || '');
            Object.keys(saved.btn || {}).forEach(function (name) { found!.setAttribute(name, saved.btn![name]); });
            if (saved.wide) { found.classList.add('modal-dlg-wide'); }
            if (saved.loading) { found.setAttribute('data-rpos-loading', saved.loading); }
            if (saved.width) { found.setAttribute('data-rpos-dialog-width', saved.width); }
            document.body.appendChild(found);
        }
        // this page's own entry already carries the address: the dialog keeps it rather than adding one (closing it
        // then only takes ?rpos_open off the address)
        history.replaceState(Object.assign({}, history.state || {}, { rposDialog: address }), '', location.href);
        pushed = false;
        // a request, never a click: a link htmx has not taken over yet would be followed as a page (and come back here)
        htmx.ajax('GET', '/' + shop() + '/' + address, { source: found, target: '#rpos-dialog-message', swap: 'innerHTML' });
    };
    // after htmx has taken over the page (its own DOMContentLoaded handler runs before this one)
    var whenReady = function () { setTimeout(function () { if (window.htmx) { reopen(); } }, 0); };
    if (document.readyState === 'complete') { whenReady(); } else { window.addEventListener('DOMContentLoaded', whenReady); }

    // grey bars shaped like what is loading while it loads (the words for screen readers): a form's fields (a label
    // over a box, five of them), or what the link names in data-rpos-loading (rows: a table such as Suspended or the
    // stock card; board: the Notice board; tables: My Remittance; "fields+rows" one under the other), drawn by
    // public/js/rpos-motion.js
    // built as elements: the label is the dialog's data-loading-label, text, never markup
    var skeleton = function (shape: string | null) {
        var box = document.createElement('div');
        box.className = 'rpos-dialog-loading';
        box.setAttribute('role', 'status');
        box.setAttribute('aria-live', 'polite');
        var label = document.createElement('span');
        label.className = 'rpos-sr';
        label.textContent = loadingLabel();
        box.appendChild(label);
        // every loading state is Sinag (#241): rpos-motion.js gives him for any shape, a form's fields too
        if (window.rposMotion && (shape || (window as Partial<Window>).rposLoadingSinag)) {
            var art = document.createElement('div');
            art.setAttribute('aria-hidden', 'true');
            art.insertAdjacentHTML('beforeend', window.rposMotion.skeleton(shape || 'fields'));
            box.appendChild(art);
            return box;
        }
        [28, 36, 22, 40, 30].forEach(function (w) {
            var field = document.createElement('div');
            field.className = 'rpos-skeleton-field';
            field.setAttribute('aria-hidden', 'true');
            var bar = document.createElement('span');
            bar.className = 'rpos-skeleton-bar';
            bar.style.width = w + '%';
            var input = document.createElement('span');
            input.className = 'rpos-skeleton-box';
            field.append(bar, input);
            box.appendChild(field);
        });
        return box;
    };

    // a dialog link was pressed: the dialog opens now, the skeleton in it until the form arrives
    var loadingLabel = function () { return (dialog() && dialog()!.getAttribute('data-loading-label')) || 'Loading…'; };
    document.addEventListener('htmx:beforeRequest', function (event) {
        var target = event.detail && event.detail.target;
        var elt = event.detail && event.detail.elt;
        if (!target || target.id !== 'rpos-dialog-message' || !elt || !elt.closest) { return; }
        var link = elt.closest<HTMLElement>('[data-rpos-dialog]');
        if (!link) { return; }
        opener = link;
        setup(link);
        target.replaceChildren(skeleton(link.getAttribute('data-rpos-loading')));
        show();
        enterHistory(link);
    });

    // the form did not come: say so inside the dialog instead of leaving it loading
    var failed = function (event: CustomEvent<RposHtmxDetail>) {
        var target = event.detail && event.detail.target;
        if (!target || target.id !== 'rpos-dialog-message' || !target.querySelector('.rpos-dialog-loading')) { return; }
        var xhr = event.detail.xhr;
        var box = document.createElement('div');
        box.className = 'tw-alert tw-alert-danger';
        box.setAttribute('role', 'alert');
        box.textContent = (xhr && xhr.status ? xhr.status + ' ' : '') + unexpected();
        target.innerHTML = '';
        target.appendChild(box);
    };
    document.addEventListener('htmx:responseError', failed);
    document.addEventListener('htmx:sendError', failed);

    // a dialog link's response has been put into the dialog: dress it and slide it in
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (!target || target.id !== 'rpos-dialog-message') { return; }
        var elt = event.detail.requestConfig && event.detail.requestConfig.elt;
        var link = elt && elt.closest ? elt.closest<HTMLElement>('[data-rpos-dialog]') : null;
        if (link && !(dialog() && dialog()!.open)) {
            opener = link;
            setup(link);
            show();
            enterHistory(link);
        }
        prepare(target);
    });

    // a form swapped inside the dialog (errors, or a fresh form after "New")
    document.addEventListener('htmx:load', function (event) {
        var el = event.detail && event.detail.elt;
        if (el && el.closest && el.closest('#rpos-dialog-message')) { prepare(el); }
    });

    var defaultAction = function () {
        var wrap = document.querySelector('#rpos-dialog-message [data-rpos-dialog-default]');
        var wanted = wrap ? wrap.getAttribute('data-rpos-dialog-default') : 'submit';
        return document.querySelector<HTMLElement>('#rpos-dialog-buttons [data-rpos-dialog-action="' + wanted + '"]')
            || document.querySelector<HTMLElement>('#rpos-dialog-buttons [data-rpos-dialog-action]');
    };

    var submit = function (action: string) {
        var form = document.querySelector<HTMLFormElement>('#rpos-dialog-message [data-rpos-dialog-form]');
        if (!form) { close(); return; }
        // a form that moves through its steps in the browser takes its own Back / Next (rpos-people.js, #253)
        if (!form.dispatchEvent(new CustomEvent<RposDialogActionDetail>('rpos-dialog-action', { bubbles: true, cancelable: true, detail: { action: action } }))) { return; }
        // a form that asks first when some fields are filled (bulk edit: typing a tax replaces every item's taxes)
        var when = form.getAttribute('data-rpos-confirm-when');
        if (when) {
            var filled = Array.prototype.some.call(form.querySelectorAll(when), function (f: HTMLInputElement) { return f.value.trim() !== ''; });
            if (filled && !window.confirm(form.getAttribute('data-rpos-confirm')!)) { return; }
        }
        var field = form.querySelector<HTMLInputElement>('[data-rpos-action]');
        if (field) { field.value = action; }
        if (form.requestSubmit) { form.requestSubmit(); } else if (window.htmx) { htmx.trigger(form, 'submit'); }
    };

    document.addEventListener('click', function (event) {
        var target = event.target as Element;
        if (!target || !target.closest) { return; }
        var d = dialog();
        if (!d) { return; }
        var action = target.closest('[data-rpos-dialog-action]');
        if (action) {
            var name = action.getAttribute('data-rpos-dialog-action')!;
            if (name === 'close') { close(); } else { submit(name); }
            return;
        }
        if (target.closest('[data-rpos-dialog-close]')) { close(); return; }
        // a click on the dimmed page beside the panel
        if (target === d) { close(); }
    });

    document.addEventListener('cancel', function (event) {
        if (event.target !== dialog()) { return; }
        event.preventDefault();
        // something inside may take Esc for itself first (the chat's picture viewer, its # list): rpos-dialog-esc
        if (!event.target!.dispatchEvent(new CustomEvent('rpos-dialog-esc', { cancelable: true }))) { return; }
        close();
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) { return; }
        var t = event.target as HTMLInputElement;
        if (!t || !t.closest) { return; }
        // the focus still on the title, where the dialog put it: Enter presses the default button
        var onTitle = t.id === 'rpos-dialog-title' && dialog() && dialog()!.open && !!document.querySelector('#rpos-dialog-message [data-rpos-dialog-form]');
        if (!onTitle && !t.closest('#rpos-dialog-message')) { return; }
        if (t.tagName === 'TEXTAREA' || t.tagName === 'BUTTON' || t.tagName === 'A' || t.type === 'file' || t.type === 'checkbox' || t.type === 'radio') { return; }
        if (t.tagName === 'SELECT') { return; }
        event.preventDefault();
        var button = defaultAction();
        if (button) { button.click(); }
    });

    document.addEventListener('rpos-dialog-close', function () { close(); });

    // ---------------------------------------------------------------- toasts, top centre (C-091)
    // one system, Sinag's (public/js/rpos-toast.js): the server's "rpos-toast", a request that failed outright (server
    // error, connection lost) and every script's toast are drawn there, once
    var unexpected = function () { return (dialog() && dialog()!.getAttribute('data-error-label')) || 'Unexpected error'; };

    // ---------------------------------------------------------------- form helpers

    // a type-ahead text field over a hidden id (the item's Tax Category): a name
    // picked from its list puts that option's id in the hidden field; anything else leaves the id as it was
    var datalistId = function (t: HTMLInputElement) {
        var name = t && t.getAttribute && t.getAttribute('data-rpos-datalist-id');
        if (!name || !t.form || !t.list) { return; }
        var hidden = t.form.querySelector<HTMLInputElement>('input[type="hidden"][name="' + name + '"]');
        if (!hidden) { return; }
        Array.prototype.forEach.call(t.list.options, function (option: HTMLOptionElement) {
            if (option.value === t.value) { hidden!.value = option.getAttribute('data-id')!; }
        });
    };
    document.addEventListener('input', function (event) { datalistId(event.target as HTMLInputElement); });

    // a field that opens once others have something, checked when one of them is left (bulk edit's Tax 2 after Tax 1);
    // emptied again, it closes again
    document.addEventListener('focusout', function (event) {
        var t = event.target as HTMLInputElement;
        if (!t || !t.form || !t.matches) { return; }
        Array.prototype.forEach.call(t.form.querySelectorAll('[data-rpos-open-after]'), function (field: HTMLInputElement) {
            var sources = field.getAttribute('data-rpos-open-after')!;
            if (!t.matches(sources)) { return; }
            var filled = Array.prototype.some.call(t.form!.querySelectorAll(sources), function (f: HTMLInputElement) { return f.value !== ''; });
            field.disabled = !filled;
        });
    });

    var prepare = function (root: Element) {
        if (!root || !root.querySelectorAll) { return; }
        Array.prototype.forEach.call(root.querySelectorAll('[data-provides="fileinput"]'), function (box) {
            box.setAttribute('data-had-picture', box.classList.contains('fileinput-exists') ? '1' : '0');
        });
        footer();
    };

    // a form in steps (#212: Cash-in / Cash-out, the closing in steps, a wallet's form) names its own footer buttons for
    // the step it is on: [data-rpos-dialog-buttons] holds [{id, label, icon, css}] (Back, Next, Save...); each presses
    // submit(id) as the link's own buttons do (the form posts rpos_action = id), "close" closes the dialog
    var footer = window.rposDialogFooter = function () {
        var spec = document.querySelector('#rpos-dialog-message [data-rpos-dialog-buttons]');
        var bar = document.getElementById('rpos-dialog-buttons');
        if (!spec || !bar) { return; }
        var list: FooterButton[] = [];
        try { list = JSON.parse(spec.getAttribute('data-rpos-dialog-buttons') || '[]'); } catch (e) { list = []; }
        if (!list.length) { list = [{ id: 'close', label: (dialog() && dialog()!.getAttribute('data-close-label')) || 'Close', icon: 'remove', css: 'btn btn-default' }]; }
        bar.innerHTML = '';
        list.forEach(function (one) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = one.css || 'btn btn-default';
            b.id = 'rpos-dialog-' + one.id;
            b.setAttribute('data-rpos-dialog-action', one.id);
            labelled(b, one.icon || 'ok', one.label || '');
            bar!.appendChild(b);
        });
    };

    document.addEventListener('change', function (event) {
        var t = event.target as HTMLInputElement;
        if (!t || !t.closest) { return; }
        if (t.type === 'file' && t.closest('[data-provides="fileinput"]')) {
            var box = t.closest('[data-provides="fileinput"]')!;
            var img = box.querySelector<HTMLImageElement>('[data-rpos-preview]');
            var name = box.querySelector('[data-rpos-filename]');
            var file = t.files && t.files[0];
            if (file) {
                // the chosen file's own size, not the stored picture's (Items: the box held its room while it loaded)
                if (img) { img.removeAttribute('width'); img.removeAttribute('height'); img.classList.add('is-loaded'); img.src = URL.createObjectURL(file); }
                if (name) { name.textContent = file.name; }
                box.classList.remove('fileinput-new');
                box.classList.add('fileinput-exists');
                var remove = box.querySelector<HTMLInputElement>('[data-rpos-remove-image]');
                if (remove) { remove.disabled = true; }
            }
        }
        datalistId(t);
        var map = t.getAttribute && t.getAttribute('data-rpos-quantities');
        if (map) {
            try {
                var values: Record<string, string> = JSON.parse(map);
                var field = document.querySelector<HTMLInputElement>(t.getAttribute('data-rpos-quantity-target')!);
                if (field) { field.value = values[t.value] !== undefined ? values[t.value] : '0'; }
            } catch (e) {}
        }
    });

    document.addEventListener('click', function (event) {
        var t = event.target as Element;
        if (!t || !t.closest) { return; }
        var dismiss = t.closest('[data-provides="fileinput"] [data-dismiss="fileinput"]');
        if (dismiss) {
            event.preventDefault();
            var box = dismiss.closest('[data-provides="fileinput"]')!;
            var input = box.querySelector<HTMLInputElement>('input[type="file"]');
            if (input) { input.value = ''; }
            var img = box.querySelector('[data-rpos-preview]');
            if (img) { img.removeAttribute('src'); }
            var shown = box.querySelector('[data-rpos-filename]');
            if (shown) { shown.textContent = ''; }
            box.classList.remove('fileinput-exists');
            box.classList.add('fileinput-new');
            var remove = box.querySelector<HTMLInputElement>('[data-rpos-remove-image]');
            if (remove) { remove.disabled = box.getAttribute('data-had-picture') !== '1'; }
            return;
        }
        var group = t.closest('[data-rpos-remove-group]');
        if (group) {
            var formGroup = group.closest('.form-group');
            if (formGroup) { formGroup.remove(); }
        }
    });

    document.addEventListener('keydown', function (event) {
        if ((event.key === 'Enter' || event.key === ' ') && (event.target as Element).matches && (event.target as Element).matches('[data-rpos-remove-group]')) {
            event.preventDefault();
            (event.target as HTMLElement).click();
        }
    });
})();
