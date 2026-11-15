/*
 * The register pickers (core/Picker.php draws bootstrap-select 1.13.18's markup), opened the way the plugin opens
 * them, without jQuery: a click (or Enter, Space, the arrows) opens the menu below the button, or above it
 * when there is not room below (the plugin's dropupAuto, its size "auto" heights); the arrows, Home / End and typed
 * letters move through the options, Enter or a click picks one, Escape or a click elsewhere closes it. A pick sets the
 * hidden select and sends its change event, so the register's forms post it (HTMX) as before. Everything listens on
 * document, so it keeps working after HTMX redraws the register.
 */
(function () {
    'use strict';

    var PICKER = '[data-rpos-picker]';

    var px = function (v: string) { return parseInt(v, 10) || 0; };
    var items = function (widget: Element): HTMLAnchorElement[] { return Array.prototype.slice.call(widget.querySelectorAll('.dropdown-menu.inner > li > a')); };
    var part = function <T extends Element = HTMLElement>(widget: Element, selector: string) { return widget.querySelector<T>(selector); };
    var openWidgets = function (): HTMLElement[] { return Array.prototype.slice.call(document.querySelectorAll(PICKER + '.open')); };

    // bootstrap-select's setMenuSize: up or down, and the heights that make a long list scroll inside the window
    var size = function (widget: HTMLElement) {
        var menu = part(widget, '.dropdown-menu.open');
        var inner = part(widget, '.inner');
        var all = items(widget);
        if (!menu || !inner) { return; }
        widget.classList.remove('dropup');
        var cs = window.getComputedStyle(menu);
        var liHeight = all.length ? all[0].parentElement!.offsetHeight : 0;
        var padding = px(cs.paddingTop) + px(cs.paddingBottom) + px(cs.borderTopWidth) + px(cs.borderBottomWidth);
        var extras = padding + px(cs.marginTop) + px(cs.marginBottom) + 2;
        var top = widget.getBoundingClientRect().top;
        var bottom = document.documentElement.clientHeight - top - widget.offsetHeight;
        var up = top - bottom > extras && liHeight * all.length + padding + extras + 50 > bottom;
        widget.classList.toggle('dropup', up);
        var min = all.length > 3 ? liHeight * 3 + extras - 2 : 0;
        var height = (up ? top : bottom) - extras;
        menu.style.maxHeight = height + 'px';
        menu.style.overflow = 'hidden';
        menu.style.minHeight = min + 'px';
        inner.style.maxHeight = (height - padding) + 'px';
        inner.style.overflowY = 'auto';
        inner.style.minHeight = Math.max(min - padding, 0) + 'px';
    };

    // the option the keyboard is on (bootstrap-select's focusItem: the "active" class)
    var activate = function (widget: Element, a: HTMLElement | null, focus: boolean) {
        var inner = part(widget, '.inner');
        items(widget).forEach(function (other) {
            if (other !== a) { other.classList.remove('active'); other.parentElement!.classList.remove('active'); }
        });
        if (!a) { return; }
        a.classList.add('active');
        a.parentElement!.classList.add('active');
        if (inner) { inner.setAttribute('aria-activedescendant', a.id); }
        if (focus) { a.focus(); } else { a.scrollIntoView({ block: 'nearest' }); }
    };

    var close = function (widget: Element, focusButton: boolean) {
        if (!widget.classList.contains('open')) { return; }
        widget.classList.remove('open');
        var button = part(widget, '.dropdown-toggle');
        if (button) {
            button.setAttribute('aria-expanded', 'false');
            if (focusButton) { button.focus(); }
        }
        // the active option goes back to the chosen one for the next opening
        var chosen = part(widget, '.dropdown-menu.inner > li.selected > a');
        activate(widget, chosen, false);
    };

    var open = function (widget: HTMLElement) {
        if (widget.classList.contains('disabled')) { return; }
        openWidgets().forEach(function (other) { if (other !== widget) { close(other, false); } });
        widget.classList.add('open');
        var button = part(widget, '.dropdown-toggle');
        if (button) { button.setAttribute('aria-expanded', 'true'); }
        size(widget);
        var inner = part(widget, '.inner');
        activate(widget, part(widget, '.dropdown-menu.inner > li.selected > a'), false);
        if (inner) { inner.focus({ preventScroll: true }); }
    };

    var choose = function (widget: Element, a: HTMLElement | null) {
        var select = part<HTMLSelectElement>(widget, 'select');
        if (!select || !a) { return; }
        var value = a.getAttribute('data-value')!;
        var changed = select.value !== value;
        select.value = value;
        items(widget).forEach(function (other) {
            var on = other === a;
            other.classList.toggle('selected', on);
            other.parentElement!.classList.toggle('selected', on);
            other.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        var text = a.textContent;
        var label = part(widget, '.filter-option-inner-inner');
        var button = part(widget, '.dropdown-toggle');
        if (label) { label.textContent = text; }
        if (button) { button.title = text; }
        close(widget, true);
        if (changed) { select.dispatchEvent(new Event('change', { bubbles: true })); }
    };

    document.addEventListener('click', function (event) {
        var t = event.target as Element | null;
        if (!t || !t.closest) { return; }
        var toggle = t.closest(PICKER + ' > .dropdown-toggle');
        if (toggle) {
            event.preventDefault();
            var widget = toggle.parentElement!;
            if (widget.classList.contains('open')) { close(widget, true); } else { open(widget); }
            return;
        }
        var a = t.closest<HTMLElement>(PICKER + ' .dropdown-menu.inner > li > a');
        if (a) {
            event.preventDefault();
            choose(a.closest(PICKER)!, a);
            return;
        }
        // a click or tap on a picker's label puts the cashier on its button, as the plugin does when its select takes the
        // focus (#350): straight to the button, never through the hidden select (0.5 px, see-through) that the label's
        // own click would focus first
        var label = t.closest<HTMLLabelElement>('label[for]');
        var labelled = label ? document.getElementById(label.htmlFor) : null;
        if (labelled && labelled.matches(PICKER + ' > select')) {
            event.preventDefault();
            var labelButton = labelled.parentElement!.querySelector<HTMLElement>('.dropdown-toggle');
            if (labelButton && !labelButton.classList.contains('disabled')) { labelButton.focus(); }
        }
        openWidgets().forEach(function (widget) { if (!widget.contains(t)) { close(widget, false); } });
    });

    // a label's click focuses the hidden select: the button takes it, as the plugin does
    document.addEventListener('focusin', function (event) {
        var select = event.target as Element | null;
        if (select && select.matches && select.matches(PICKER + ' > select')) {
            var button = select.parentElement!.querySelector<HTMLElement>('.dropdown-toggle');
            if (button && !button.classList.contains('disabled')) { button.focus(); }
        }
    });

    var typed = '';
    var typedAt = 0;

    document.addEventListener('keydown', function (event) {
        var t = event.target as Element | null;
        if (!t || !t.closest) { return; }
        var widget = t.closest<HTMLElement>(PICKER);
        if (!widget || widget.classList.contains('disabled')) { return; }
        var key = event.key;
        if (!widget.classList.contains('open')) {
            if (t.matches('.dropdown-toggle') && (key === 'ArrowDown' || key === 'ArrowUp')) {
                event.preventDefault();
                open(widget);
            }
            return;
        }
        var all = items(widget);
        var current = all.indexOf(part(widget, '.dropdown-menu.inner > li.active > a') as HTMLAnchorElement); // none active: null, -1
        var go = function (i: number) { event.preventDefault(); activate(widget!, all[Math.max(0, Math.min(all.length - 1, i))], true); };
        if (key === 'ArrowDown') { go(current + 1); return; }
        if (key === 'ArrowUp') { go(current < 0 ? all.length - 1 : current - 1); return; }
        if (key === 'Home') { go(0); return; }
        if (key === 'End') { go(all.length - 1); return; }
        var typing = typed !== '' && Date.now() - typedAt <= 1000;
        if (key === 'Enter' || (key === ' ' && !typing)) {
            if (current >= 0) { event.preventDefault(); choose(widget, all[current]); }
            return;
        }
        if (key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close(widget, true);
            // the register's Esc (cancel the sale, public/js/rpos-sales.js) must not follow this one
            var button = part<HTMLElement & { _rposEscaped?: boolean }>(widget, '.dropdown-toggle');
            if (button) { button._rposEscaped = true; }
            return;
        }
        if (key === 'Tab') { close(widget, false); return; }
        if (key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
            var now = Date.now();
            typed = (now - typedAt > 1000 ? '' : typed) + key.toLowerCase();
            typedAt = now;
            var from = current < 0 ? 0 : current;
            for (var n = 0; n < all.length; n++) {
                var i = (from + (typed.length === 1 ? n + 1 : n)) % all.length;
                if (all[i].textContent.trim().toLowerCase().indexOf(typed) === 0) { go(i); return; }
            }
        }
    }, true);

    // the menu follows the window, as the plugin's size "auto" does on scroll and resize
    var resize = function () { openWidgets().forEach(size); };
    window.addEventListener('resize', resize);
    window.addEventListener('scroll', resize, { passive: true });

    // a data-width="auto" picker is sized once as soon as it is drawn (the plugin's setWidth: liHeight + setMenuSize on
    // "loaded"), so one low on the page already shows the up chevron (dropup) before it is opened
    var sizeAuto = function (root: Document | Element) {
        if (!root || !root.querySelectorAll) { return; }
        Array.prototype.forEach.call(root.querySelectorAll(PICKER), function (widget: HTMLElement) {
            if (widget.classList.contains('open') || !widget.querySelector('select[data-width="auto"]')) { return; }
            widget.classList.add('open'); // measured while shown, in the same task: nothing is painted open
            size(widget);
            widget.classList.remove('open');
        });
    };
    document.addEventListener('htmx:afterSettle', function (event) { sizeAuto(event.detail && event.detail.target); });
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(function (root) { sizeAuto(root); });
})();
