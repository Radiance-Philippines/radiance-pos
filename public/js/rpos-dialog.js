/*
 * The record dialog and the toasts (modules/table/views/dialog.php), RadOSPOS's dialog_support (manage_tables.js)
 * with HTMX doing the loading:
 * - a [data-rpos-dialog] link or button GETs its form into #rpos-dialog-message; the dialog then slides in from the
 *   right (CSS: .modal-dlg.in), titled with the link's title, its footer buttons from the link's data-btn-* attributes
 *   (submit, new; none = Close), as bootstrap3-dialog drew them;
 * - Submit / New post the form in the dialog (New saves and keeps the dialog open for the next item); Enter in a
 *   field presses the default button (New in a "New ..." dialog, else Submit), as OSPOS's hotkey;
 * - the server answers "rpos-dialog-close" (HX-Trigger) to close it, "rpos-toast" to show a message at the top centre;
 * - Esc, the x, or a click beside the panel close it; focus goes back to what opened it;
 * - small form helpers: the picture preview / remove, removing an attribute field, a location's quantity.
 */
(function () {
    'use strict';

    var dialog = function () { return document.getElementById('rpos-dialog'); };
    var opener = null;
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    var closing = null;

    var buttonSpecs = function (link) {
        var specs = [];
        if (link.hasAttribute('data-btn-submit')) { specs.push({ id: 'submit', label: link.getAttribute('data-btn-submit'), css: 'btn btn-primary' }); }
        if (link.hasAttribute('data-btn-new')) { specs.push({ id: 'new', label: link.getAttribute('data-btn-new'), css: 'btn btn-default' }); }
        if (specs.length === 0) { specs.push({ id: 'close', label: dialog().getAttribute('data-close-label') || 'Close', css: 'btn btn-primary' }); }
        return specs;
    };

    var setup = function (link) {
        var d = dialog();
        document.getElementById('rpos-dialog-title').textContent = link.getAttribute('title') || '';
        var bar = document.getElementById('rpos-dialog-buttons');
        bar.innerHTML = '';
        buttonSpecs(link).forEach(function (spec) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = spec.css;
            b.id = spec.id;
            b.setAttribute('data-rpos-dialog-action', spec.id);
            b.textContent = spec.label;
            bar.appendChild(b);
        });
        d.classList.toggle('modal-dlg-wide', link.classList.contains('modal-dlg-wide'));
    };

    var show = function () {
        var d = dialog();
        if (closing) { clearTimeout(closing); closing = null; }
        if (!d.open) {
            d.style.display = 'block';
            d.showModal();
            document.body.classList.add('modal-open');
            requestAnimationFrame(function () { requestAnimationFrame(function () { d.classList.add('in'); }); });
        }
        focusFirst();
    };

    var focusFirst = function () {
        // a touch screen keeps its keyboard down until a field is tapped
        if (window.matchMedia('(pointer: coarse)').matches) { return; }
        var d = dialog();
        var field = d.querySelector('#rpos-dialog-message input:not([type="hidden"]):not([disabled]):not([type="file"]), #rpos-dialog-message select:not([disabled]), #rpos-dialog-message textarea:not([disabled])');
        if (field) { field.focus({ preventScroll: true }); } else { d.querySelector('[data-rpos-dialog-close]').focus(); }
    };

    var close = function () {
        var d = dialog();
        if (!d || !d.open) { return; }
        d.classList.remove('in');
        var done = function () {
            closing = null;
            d.close();
            d.style.display = '';
            document.body.classList.remove('modal-open');
            document.getElementById('rpos-dialog-message').innerHTML = '';
            if (opener && document.contains(opener)) { opener.focus({ preventScroll: true }); }
            opener = null;
        };
        closing = setTimeout(done, reduced.matches ? 0 : 300);
    };

    // a dialog link's response has been put into the dialog: dress it and slide it in
    document.addEventListener('htmx:afterSwap', function (event) {
        var target = event.detail && event.detail.target;
        if (!target || target.id !== 'rpos-dialog-message') { return; }
        var elt = event.detail.requestConfig && event.detail.requestConfig.elt;
        var link = elt && elt.closest ? elt.closest('[data-rpos-dialog]') : null;
        if (link) {
            opener = link;
            setup(link);
            show();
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
        return document.querySelector('#rpos-dialog-buttons [data-rpos-dialog-action="' + wanted + '"]')
            || document.querySelector('#rpos-dialog-buttons [data-rpos-dialog-action]');
    };

    var submit = function (action) {
        var form = document.querySelector('#rpos-dialog-message [data-rpos-dialog-form]');
        if (!form) { close(); return; }
        // a form that asks first when some fields are filled (bulk edit: typing a tax replaces every item's taxes)
        var when = form.getAttribute('data-rpos-confirm-when');
        if (when) {
            var filled = Array.prototype.some.call(form.querySelectorAll(when), function (f) { return f.value.trim() !== ''; });
            if (filled && !window.confirm(form.getAttribute('data-rpos-confirm'))) { return; }
        }
        var field = form.querySelector('[data-rpos-action]');
        if (field) { field.value = action; }
        if (form.requestSubmit) { form.requestSubmit(); } else if (window.htmx) { htmx.trigger(form, 'submit'); }
    };

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) { return; }
        var d = dialog();
        if (!d) { return; }
        var action = target.closest('[data-rpos-dialog-action]');
        if (action) {
            var name = action.getAttribute('data-rpos-dialog-action');
            if (name === 'close') { close(); } else { submit(name); }
            return;
        }
        if (target.closest('[data-rpos-dialog-close]')) { close(); return; }
        // a click on the dimmed page beside the panel
        if (target === d) { close(); }
    });

    document.addEventListener('cancel', function (event) {
        if (event.target === dialog()) { event.preventDefault(); close(); }
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.isComposing) { return; }
        var t = event.target;
        if (!t || !t.closest || !t.closest('#rpos-dialog-message')) { return; }
        if (t.tagName === 'TEXTAREA' || t.tagName === 'BUTTON' || t.tagName === 'A' || t.type === 'file' || t.type === 'checkbox' || t.type === 'radio') { return; }
        if (t.tagName === 'SELECT') { return; }
        event.preventDefault();
        var button = defaultAction();
        if (button) { button.click(); }
    });

    document.addEventListener('rpos-dialog-close', function () { close(); });

    // ---------------------------------------------------------------- toasts, top centre (C-091)
    var toast = function (message, type) {
        var box = document.getElementById('rpos-toasts');
        if (!box || !message) { return; }
        var item = document.createElement('div');
        item.className = 'alert alert-' + (type === 'danger' ? 'danger' : 'success') + ' rpos-toast';
        item.setAttribute('role', type === 'danger' ? 'alert' : 'status');
        var text = document.createElement('span');
        text.textContent = message;
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'close';
        x.setAttribute('aria-label', dialog() ? (dialog().getAttribute('data-close-label') || 'Close') : 'Close');
        x.innerHTML = '&times;';
        x.addEventListener('click', function () { item.remove(); refresh(); });
        item.appendChild(text);
        item.appendChild(x);
        box.appendChild(item);
        refresh();
        setTimeout(function () {
            item.classList.add('rpos-toast-out');
            setTimeout(function () { item.remove(); refresh(); }, 300);
        }, type === 'danger' ? 7000 : 4000);
    };

    // the popover sits in the top layer: shown again after a dialog opens so it stays above it
    var refresh = function () {
        var box = document.getElementById('rpos-toasts');
        if (!box || !box.showPopover) { return; }
        try {
            if (box.matches(':popover-open')) { box.hidePopover(); }
            if (box.children.length) { box.showPopover(); }
        } catch (e) {}
    };

    document.addEventListener('rpos-toast', function (event) {
        var detail = event.detail || {};
        toast(detail.message, detail.type);
    });

    // a request that failed outright (server error, connection lost); a refusal that explains itself (HX-Trigger) is
    // already a toast
    var unexpected = function () { return (dialog() && dialog().getAttribute('data-error-label')) || 'Unexpected error'; };
    document.addEventListener('htmx:responseError', function (event) {
        var xhr = event.detail && event.detail.xhr;
        if (xhr && xhr.getResponseHeader('HX-Trigger')) { return; }
        toast((xhr && xhr.status ? xhr.status + ' ' : '') + unexpected(), 'danger');
    });
    document.addEventListener('htmx:sendError', function () { toast(unexpected(), 'danger'); });

    // ---------------------------------------------------------------- form helpers
    var prepare = function (root) {
        if (!root || !root.querySelectorAll) { return; }
        Array.prototype.forEach.call(root.querySelectorAll('[data-provides="fileinput"]'), function (box) {
            box.setAttribute('data-had-picture', box.classList.contains('fileinput-exists') ? '1' : '0');
        });
    };

    document.addEventListener('change', function (event) {
        var t = event.target;
        if (!t || !t.closest) { return; }
        if (t.type === 'file' && t.closest('[data-provides="fileinput"]')) {
            var box = t.closest('[data-provides="fileinput"]');
            var img = box.querySelector('[data-rpos-preview]');
            var name = box.querySelector('[data-rpos-filename]');
            var file = t.files && t.files[0];
            if (file) {
                if (img) { img.src = URL.createObjectURL(file); }
                if (name) { name.textContent = file.name; }
                box.classList.remove('fileinput-new');
                box.classList.add('fileinput-exists');
                var remove = box.querySelector('[data-rpos-remove-image]');
                if (remove) { remove.disabled = true; }
            }
        }
        var map = t.getAttribute && t.getAttribute('data-rpos-quantities');
        if (map) {
            try {
                var values = JSON.parse(map);
                var field = document.querySelector(t.getAttribute('data-rpos-quantity-target'));
                if (field) { field.value = values[t.value] !== undefined ? values[t.value] : '0'; }
            } catch (e) {}
        }
    });

    document.addEventListener('click', function (event) {
        var t = event.target;
        if (!t || !t.closest) { return; }
        var dismiss = t.closest('[data-provides="fileinput"] [data-dismiss="fileinput"]');
        if (dismiss) {
            event.preventDefault();
            var box = dismiss.closest('[data-provides="fileinput"]');
            var input = box.querySelector('input[type="file"]');
            if (input) { input.value = ''; }
            var img = box.querySelector('[data-rpos-preview]');
            if (img) { img.removeAttribute('src'); }
            var shown = box.querySelector('[data-rpos-filename]');
            if (shown) { shown.textContent = ''; }
            box.classList.remove('fileinput-exists');
            box.classList.add('fileinput-new');
            var remove = box.querySelector('[data-rpos-remove-image]');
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
        if ((event.key === 'Enter' || event.key === ' ') && event.target.matches && event.target.matches('[data-rpos-remove-group]')) {
            event.preventDefault();
            event.target.click();
        }
    });
})();
