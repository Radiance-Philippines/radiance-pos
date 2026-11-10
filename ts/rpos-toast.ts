/*
 * The toasts, one system for every page, said by Sinag (#108; owner, 2026-10-25: "animate the mascot like it will pop
 * up from nowhere ... as if the mascot is the one speaking the notif/toast. like a chat bubble?? then disappear after
 * the notif."). Sinag (the footer's sun, modules/templates/views/sinag.php) pops in at the top centre, just under the
 * top bar and the menu (their buttons stay clickable), and says the message in a speech bubble beside it; its face
 * follows the message (a wink and a grin for success, calm for info, worried for a warning, "oops" for an error; with
 * several, the most serious one's). When the last bubble goes, Sinag goes with it.
 * - Raised by the server's HX-Trigger {"rpos-toast": {"message", "type"}} (htmx fires it on the element that asked,
 *   it bubbles to document: listened to here only, so a Settings save shows ONE toast), by a script's "rpos-toast"
 *   event, or by window.rposToast(message, type, open). type: success (default), info, warning, danger. open: a
 *   dialog link's selector or a function; the text then opens it (a live notice or chat message, rpos-chat.js).
 *   next (#159): the usual next steps after the action, pills under the words: {"label", "href"} (a page),
 *   {"label", "dialog"} (opens in the slide-over, as a dialog link), {"label", "post"} (an action) or {"label",
 *   "barcodes", "ids"} (the label sheet in a new tab, rpos-barcodes.js), one or a list;
 *   "Receive stock" and "Print its label" after a new item, "Receive it" after an order, "Ring it again" after a void.
 *   The same message already showing or waiting is not shown twice: its time starts again.
 * - At most 3 bubbles at once (2 on a phone), one under the other, the rest wait their turn. Each stays long enough to
 *   read: 4 s for success, 5 s info, 6 s a warning, 7 s an error, plus 60 ms for each character after the first 40,
 *   at most 12 / 12 / 15 / 20 s. The time stands still while the pointer is on a bubble, the focus is in one, or the
 *   page is hidden; then it goes on (at least 1 s more).
 * - The x closes one (44 px on touch); Escape closes the one with the focus or under the pointer (and nothing else:
 *   the register's Escape still cancels a sale otherwise).
 * - A request that failed without saying why (no HX-Trigger) is said once, here: its text/plain answer (the guard's
 *   "This form has expired"), else the page's own words (data-rpos-failed: Settings), else "<status> Unexpected error".
 * - Motion: CSS keyframes on transform and opacity (public/css/rpos-toast.css) started by a class, once per toast; no
 *   timer runs and nothing moves while nothing changes; prefers-reduced-motion: reduce makes it a plain fade. Sizes
 *   come from a ResizeObserver; the only layout read is where the header ends, as the first bubble comes (and while
 *   the page scrolls with a bubble showing), before anything is written: no forced reflow.
 * The bubbles sit in a popover (the top layer); while the slide-over dialog is open they move into it, so they stay
 * above it and can still be closed (a modal dialog makes everything outside it inert; on Chrome before 114, which has
 * no popover, the dialog is the top layer). ES2015, no :has() (Chrome 99 / 109 cashier PCs).
 */
(function () {
    'use strict';
    type Kind = 'success' | 'info' | 'warning' | 'danger';
    // one message, waiting its turn (el: null) or on screen
    interface Toast {
        message: string;
        kind: Kind;
        open: string | (() => void) | null;
        next: RposToastNext | RposToastNext[] | null;
        /** ms it has still to show, from since (clock()) while its timer runs */
        left: number;
        timer: number | null;
        since: number;
        leaving: boolean;
        el: HTMLDivElement | null;
        /** the timer that takes it away once it has faded */
        gone?: number;
        /** its height, as the ResizeObserver last told it */
        height?: number;
    }
    if (window.rposToast) { return; }

    var GAP = 8;
    var BASE: Record<Kind, number> = { success: 4000, info: 5000, warning: 6000, danger: 7000 };
    var MOST: Record<Kind, number> = { success: 12000, info: 12000, warning: 15000, danger: 20000 };
    var RANK: Record<Kind, number> = { success: 0, info: 1, warning: 2, danger: 3 };
    var OUT = 200, LEAVE = 260, FADE = 150;
    var media = function (q: string) { return window.matchMedia ? window.matchMedia(q) : { matches: false }; };
    var reduced = media('(prefers-reduced-motion: reduce)');
    var phone = media('(max-width: 767px)');
    var popover = typeof HTMLElement === 'function' && typeof HTMLElement.prototype.showPopover === 'function';
    var clock = function () { return window.performance && performance.now ? performance.now() : Date.now(); };
    var X_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';

    // region and stack: set by ready(), which every toast goes through first (so taken as there, !, after it)
    var region: HTMLElement | null = null, stack: HTMLElement | null = null, sun: Element | null = null, face: Element | null = null;
    var shown: Toast[] = [];   // on screen, in order (the ones leaving too, flagged)
    var waiting: Toast[] = []; // their turn comes when one leaves
    var hover: Element | null = null, focused = false, hidden = false;
    var leaveTimer: number | null = null, hop = false, back: HTMLElement | null = null, placed = '', widest = 0;

    var kindOf = function (type: string | null | undefined): Kind {
        if (type === 'danger' || type === 'error') { return 'danger'; }
        return type === 'warning' || type === 'info' ? type : 'success';
    };
    var duration = function (kind: Kind, message: string) { return Math.min(MOST[kind], BASE[kind] + Math.max(0, message.length - 40) * 60); };
    var label = function (name: string, fallback: string) { return (region && region.getAttribute('data-' + name)) || fallback; };
    var visible = function () { return shown.filter(function (t) { return !t.leaving; }); };
    var dialogOpen = function () { var d = document.getElementById('rpos-dialog') as HTMLDialogElement | null; return d && d.open ? d : null; };

    // ---------------------------------------------------------------- the region (modules/table/views/dialog.php)
    var ready = function () {
        if (region && document.documentElement.contains(region)) { return true; }
        if (!document.body) { return false; }
        region = document.getElementById('rpos-toasts');
        if (!region) {
            // a page without the layout's dialog: the bubbles alone
            region = document.createElement('div');
            region.id = 'rpos-toasts';
            region.className = 'rpos-toasts';
            region.setAttribute('role', 'status');
            region.setAttribute('aria-live', 'polite');
            if (popover) { region.setAttribute('popover', 'manual'); }
        }
        stack = region.querySelector<HTMLElement>('.rpos-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'rpos-toast-stack';
            region.appendChild(stack);
        }
        sun = region.querySelector('.rpos-toast-sinag');
        face = sun ? sun.querySelector('.rpos-sinag') : null;
        if (sizes) { sizes.observe(stack); }
        // outside the page's .wrapper, as bootstrap-notify appended to <body>
        if (region.parentNode !== document.body) { document.body.appendChild(region); }
        region.addEventListener('pointerover', function (e) {
            var el = e.target && (e.target as Element).closest ? (e.target as Element).closest('.rpos-toast') : null;
            if (el && hover !== el) { hover = el; hold(); }
        });
        region.addEventListener('pointerout', function (e) {
            var to = e.relatedTarget && (e.relatedTarget as Element).closest ? (e.relatedTarget as Element).closest('.rpos-toast') : null;
            if (to && region!.contains(to)) { hover = to; return; }
            if (hover) { hover = null; hold(); }
        });
        region.addEventListener('focusin', function (e) {
            if (!focused) { back = e.relatedTarget && !region!.contains(e.relatedTarget as Node) ? e.relatedTarget as HTMLElement : back; }
            focused = true;
            hold();
        });
        region.addEventListener('focusout', function (e) {
            if (e.relatedTarget && region!.contains(e.relatedTarget as Node)) { return; }
            focused = false;
            hold();
        });
        region.addEventListener('click', function (e) {
            var x = e.target && (e.target as Element).closest ? (e.target as Element).closest('.rpos-toast-close') : null;
            if (x) { dismiss(find(x), true); }
        });
        region.addEventListener('animationend', function (e) {
            if (e.target === sun) { sun!.classList.remove('is-hop-a', 'is-hop-b'); region!.classList.remove('is-popping'); }
        });
        return true;
    };

    // where the bubbles sit: under the sticky header (the top bar and the menu stay clickable); with the slide-over
    // dialog open, beside its panel when there is room, else under the panel's title and x
    var place = function () {
        var top = 12, left = 0, right = 0;
        var d = dialogOpen();
        var panel = d && d.querySelector<HTMLElement>('.modal-dialog');
        if (panel) {
            var room = panel.offsetLeft;
            if (room >= 420) {
                right = Math.max(0, window.innerWidth - room);
                top = 16;
            } else {
                var head = panel.querySelector<HTMLElement>('.modal-header');
                top = panel.offsetTop + (head ? head.offsetTop + head.offsetHeight : 0) + GAP;
            }
        } else {
            var header = document.getElementById('radiance_header');
            if (header) { top = Math.max(0, Math.round(header.getBoundingClientRect().bottom)) + GAP; }
        }
        var key = top + ' ' + left + ' ' + right;
        if (key === placed) { return; }
        placed = key;
        region!.style.setProperty('--rpos-toast-top', top + 'px');
        region!.style.setProperty('--rpos-toast-left', left + 'px');
        region!.style.setProperty('--rpos-toast-right', right + 'px');
    };
    var framed = false;
    var replace = function () {
        if (framed || !region || !region.classList.contains('is-on')) { return; }
        framed = true;
        requestAnimationFrame(function () { framed = false; if (region!.classList.contains('is-on')) { place(); } });
    };
    window.addEventListener('scroll', replace, { passive: true });
    window.addEventListener('resize', replace, { passive: true });

    // on screen above everything: the top layer (a popover shown last is above an open dialog), inside the open dialog
    // (outside it, a modal dialog makes everything inert: a bubble there could be seen but not closed; and without
    // popover, Chrome before 114, the dialog is the top layer). The caller has placed it first, while nothing of it was
    // redrawn yet.
    var mount = function (again: boolean) {
        var host = dialogOpen() || document.body;
        if (region!.parentNode !== host) { host.appendChild(region!); }
        region!.classList.add('is-on');
        if (popover) {
            try {
                var open = region!.matches(':popover-open');
                if (open && again) { region!.hidePopover(); open = false; }
                if (!open) { region!.showPopover(); }
            } catch (e) {}
        }
    };
    var unmount = function () {
        region!.classList.remove('is-on', 'is-popping', 'is-leaving');
        if (sun) { sun.classList.remove('is-hop-a', 'is-hop-b'); }
        if (popover) { try { if (region!.matches(':popover-open')) { region!.hidePopover(); } } catch (e) {} }
        if (region!.parentNode !== document.body) { document.body.appendChild(region!); }
        stack!.style.minWidth = '';
        widest = 0;
    };

    // ---------------------------------------------------------------- one toast
    var find = function (el: Element | null) {
        var item = el && el.closest ? el.closest('.rpos-toast') : null;
        for (var i = 0; i < shown.length; i++) { if (shown[i].el === item) { return shown[i]; } }
        return null;
    };

    var build = function (t: Toast) {
        var el = document.createElement('div');
        el.className = 'rpos-toast rpos-toast-' + t.kind;
        el.setAttribute('role', t.kind === 'danger' ? 'alert' : 'status');
        var bubble = document.createElement('div');
        bubble.className = 'rpos-toast-bubble';
        var text = document.createElement(t.open ? 'button' : 'span');
        text.className = 'rpos-toast-text' + (t.open ? ' rpos-toast-open' : '');
        text.textContent = t.message;
        if (t.open) {
            (text as HTMLButtonElement).type = 'button';
            text.addEventListener('click', function () {
                dismiss(t, true);
                if (typeof t.open === 'function') { t.open(); return; }
                var link = document.querySelector<HTMLElement>(t.open!);
                if (link) { link.click(); }
            });
        }
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'rpos-toast-close';
        x.setAttribute('aria-label', label('close-label', 'Close'));
        x.innerHTML = X_ICON;
        bubble.appendChild(text);
        bubble.appendChild(x);
        // the next steps (#159): a page (href), a dialog the slide-over opens (dialog) or an action (post); htmx reads
        // the new links' attributes
        var steps = Array.isArray(t.next) ? t.next : (t.next ? [t.next] : []);
        steps.forEach(function (step) {
            if (!step || !step.label || !(step.href || step.dialog || step.post || step.barcodes)) { return; }
            var go = document.createElement(step.post || step.barcodes ? 'button' : 'a');
            go.className = 'rpos-toast-next';
            var goIcon = document.createElement('span');
            goIcon.className = 'glyphicon glyphicon-' + (step.barcodes ? 'barcode' : 'arrow-right') + ' rpos-icon';
            goIcon.setAttribute('aria-hidden', 'true');
            go.appendChild(goIcon);
            go.appendChild(document.createTextNode(step.label));
            if (step.barcodes) {
                // the label sheet in a new tab (rpos-barcodes.js), for the items it names
                go.type = 'button';
                go.setAttribute('data-rpos-barcodes', step.barcodes);
                go.setAttribute('data-rpos-barcodes-ids', (step.ids || []).join(','));
            } else if (step.post) {
                go.type = 'button';
                go.setAttribute('hx-post', step.post);
                go.setAttribute('hx-swap', 'none');
            } else {
                (go as HTMLAnchorElement).href = (step.href || step.dialog)!;
            }
            if (step.dialog) {
                go.className += ' modal-dlg';
                go.setAttribute('data-rpos-dialog', '');
                go.setAttribute('title', step.label);
                go.setAttribute('hx-get', step.dialog);
                go.setAttribute('hx-target', '#rpos-dialog-message');
                go.setAttribute('hx-swap', 'innerHTML');
            }
            go.addEventListener('click', function () { dismiss(t, true); });
            if (bubble.className.indexOf('has-next') < 0) { bubble.className += ' has-next'; }
            bubble.appendChild(go);
            if ((step.dialog || step.post) && window.htmx) { window.htmx.process(go); }
        });
        el.appendChild(bubble);
        el.addEventListener('animationend', function (e) { if (e.target === bubble && !t.leaving) { el.classList.remove('is-in'); } });
        return el;
    };

    // the face of the most serious message on screen
    var mood = function () {
        if (!face) { return; }
        var kind: Kind = 'success';
        visible().forEach(function (t) { if (RANK[t.kind] > RANK[kind]) { kind = t.kind; } });
        if (face.getAttribute('data-face') !== kind) { face.setAttribute('data-face', kind); }
    };

    var talk = function () {
        if (!sun || reduced.matches) { return; }
        hop = !hop;
        sun.classList.remove(hop ? 'is-hop-b' : 'is-hop-a');
        sun.classList.add(hop ? 'is-hop-a' : 'is-hop-b');
    };

    var paused = function () { return hover !== null || focused || hidden; };
    var start = function (t: Toast) {
        clearTimeout(t.timer!); // (null too: nothing to clear)
        t.timer = null;
        if (t.leaving || paused()) { return; }
        t.since = clock();
        t.timer = setTimeout(function () { dismiss(t, false); }, t.left);
    };
    var hold = function () {
        var stop = paused();
        shown.forEach(function (t) {
            if (t.leaving) { return; }
            if (stop) {
                if (t.timer) {
                    clearTimeout(t.timer);
                    t.timer = null;
                    t.left = Math.max(0, t.left - (clock() - t.since));
                }
            } else if (!t.timer) {
                t.left = Math.max(t.left, 1000);
                start(t);
            }
        });
    };

    var present = function (t: Toast) {
        var first = !region!.classList.contains('is-on') || region!.classList.contains('is-leaving');
        // where it goes, read before anything of it is drawn again
        if (first) { place(); }
        if (region!.classList.contains('is-leaving')) {
            // a new message while Sinag was leaving: it stays (the last bubble's leave is over at once)
            clearTimeout(leaveTimer!);
            leaveTimer = null;
            region!.classList.remove('is-leaving');
            shown.filter(function (s) { return s.leaving; }).forEach(function (s) { remove(s); });
        }
        t.el = build(t);
        t.el.classList.add('is-in');
        stack!.appendChild(t.el);
        shown.push(t);
        if (first) {
            if (sun) { sun.classList.remove('is-hop-a', 'is-hop-b'); }
            mount(false);
            region!.classList.add('is-popping');
        } else {
            talk();
        }
        mood();
        start(t);
        if (sizes) { sizes.observe(t.el); }
    };

    // Sizes, told by the browser once it has laid the frame out (a ResizeObserver: nothing here reads the layout, so
    // nothing forces a reflow): a bubble's height (the ones under it move up by that much when it goes), and the
    // group's width: it keeps it while it shows (a shorter bubble leaving does not move Sinag); a wider one coming
    // widens it, and the group slides into its new centre.
    var sizes = typeof window.ResizeObserver === 'function' ? new ResizeObserver(function (entries) {
        entries.forEach(function (entry) {
            if (entry.target === stack) {
                var w = entry.contentRect.width;
                if (!region!.classList.contains('is-on') || w <= widest) { return; }
                if (widest && !reduced.matches) { slide(region!, (w - widest) / 2, 'X'); }
                widest = w;
                stack!.style.minWidth = w + 'px';
                return;
            }
            var t = find(entry.target);
            if (t) { t.height = entry.contentRect.height; }
        });
    }) : null;

    // FLIP: an element drawn at its new place, moved back by d px with a transform, then let go (no layout read)
    var slide = function (el: HTMLElement, d: number, axis: 'X' | 'Y') {
        el.classList.remove('is-sliding');
        el.style.transform = 'translate' + axis + '(' + d + 'px)';
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                el.classList.add('is-sliding');
                el.style.transform = '';
                setTimeout(function () { el.classList.remove('is-sliding'); }, 260);
            });
        });
    };

    var remove = function (t: Toast) {
        clearTimeout(t.timer!);
        clearTimeout(t.gone);
        if (t.el && sizes) { sizes.unobserve(t.el); }
        if (t.el && t.el.parentNode) { t.el.parentNode.removeChild(t.el); }
        var i = shown.indexOf(t);
        if (i >= 0) { shown.splice(i, 1); }
    };

    var dismiss = function (t: Toast | null, byPerson: boolean) {
        if (!t || t.leaving) { return; }
        var hadFocus = region!.contains(document.activeElement);
        t.leaving = true;
        clearTimeout(t.timer!);
        t.timer = null;
        if (hover === t.el) { hover = null; }
        if (visible().length === 0 && waiting.length === 0) {
            // the last one: Sinag and the bubble leave together
            t.el!.classList.add('is-out');
            region!.classList.remove('is-popping');
            if (sun) { sun.classList.remove('is-hop-a', 'is-hop-b'); }
            region!.classList.add('is-leaving');
            leaveTimer = setTimeout(function () {
                leaveTimer = null;
                shown.slice().forEach(remove);
                unmount();
                focused = false;
                hover = null;
            }, reduced.matches ? FADE : LEAVE);
        } else {
            // its height as the ResizeObserver last told it (read here only without one: Chrome before 64)
            var height = (t.height !== undefined ? t.height : t.el!.offsetHeight) + GAP;
            t.el!.classList.add('is-out');
            t.gone = setTimeout(function () {
                var below: Element[] = [];
                var next = t.el!.nextElementSibling;
                while (next) { below.push(next); next = next.nextElementSibling; }
                remove(t);
                if (!reduced.matches) { below.forEach(function (el) { slide(el as HTMLElement, height, 'Y'); }); }
                pump();
            }, reduced.matches ? FADE : OUT);
            mood();
        }
        // the focus was on this one: to the next bubble's x, or back where it came from
        if (hadFocus && byPerson) {
            var rest = visible();
            var target = rest.length ? rest[0].el!.querySelector<HTMLElement>('.rpos-toast-close') : (back && document.documentElement.contains(back) ? back : null);
            if (target) { target.focus({ preventScroll: true }); }
            if (!rest.length) { focused = false; back = null; }
        }
    };

    var pump = function () {
        var room = (phone.matches ? 2 : 3) - visible().length;
        while (room > 0 && waiting.length) {
            present(waiting.shift()!);
            room--;
        }
    };

    // ---------------------------------------------------------------- raising one
    var toast = function (message, type, open, next) {
        message = message === null || message === undefined ? '' : String(message).trim();
        if (!message || !ready()) { return; }
        var kind = kindOf(type);
        // the same thing said again: once, its time starting again
        for (var i = 0; i < shown.length; i++) {
            var s = shown[i];
            if (!s.leaving && s.kind === kind && s.message === message) {
                s.left = duration(kind, message);
                start(s);
                talk();
                return;
            }
        }
        for (var j = 0; j < waiting.length; j++) {
            if (waiting[j].kind === kind && waiting[j].message === message) { return; }
        }
        waiting.push({ message: message as string, kind: kind, open: open || null, next: next || null, left: duration(kind, message as string) + (next ? 3000 : 0), timer: null, since: 0, leaving: false, el: null });
        pump();
    } as RposToast;
    // shown again above a dialog opened after it (rpos-dialog.js), placed for it
    toast.raise = function () {
        if (!region || !region.classList.contains('is-on')) { return; }
        place();
        mount(true);
    };
    window.rposToast = toast;

    document.addEventListener('rpos-toast', function (event) {
        var detail = (event as CustomEvent<RposToastDetail>).detail || {};
        toast(detail.message, detail.type, detail.open, detail.next);
    });

    // Escape: the toast with the focus, or the one under the pointer; nothing else hears it then
    window.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' && event.key !== 'Esc') { return; }
        if (!region || !region.classList.contains('is-on')) { return; }
        var t = region.contains(document.activeElement) ? find(document.activeElement) : (hover ? find(hover) : null);
        if (!t) { return; }
        event.preventDefault();
        event.stopPropagation();
        dismiss(t, true);
    }, true);

    // the page out of sight (another tab, the screen locked): the time stands still
    document.addEventListener('visibilitychange', function () {
        hidden = document.visibilityState === 'hidden';
        hold();
    });

    // a slide-over dialog closed: the bubbles go back out of it (no popover) and take their place again
    document.addEventListener('close', function (event) {
        if (event.target && (event.target as Element).id === 'rpos-dialog' && region && region.classList.contains('is-on')) { place(); mount(false); }
    }, true);

    // ---------------------------------------------------------------- a request that failed without saying why
    var plain = function (xhr: XMLHttpRequest | undefined) {
        if (!xhr || !/^text\/plain/i.test(xhr.getResponseHeader('Content-Type') || '')) { return ''; }
        var text = String(xhr.responseText || '').trim();
        return text.length <= 300 ? text : '';
    };
    var pageWords = function (elt: Element | undefined) {
        var el = elt && elt.closest ? elt.closest('[data-rpos-failed]') : null;
        return el ? el.getAttribute('data-rpos-failed') : '';
    };
    var unexpected = function () {
        var d = document.getElementById('rpos-dialog');
        return label('error-label', (d && d.getAttribute('data-error-label')) || 'Unexpected error');
    };
    document.addEventListener('htmx:responseError', function (event) {
        var detail = event.detail || {};
        var xhr = detail.xhr;
        // a refusal that explains itself (HX-Trigger) is already a toast
        if (xhr && xhr.getResponseHeader('HX-Trigger')) { return; }
        toast(plain(xhr) || pageWords(detail.elt) || ((xhr && xhr.status ? xhr.status + ' ' : '') + unexpected()), 'danger');
    });
    document.addEventListener('htmx:sendError', function (event) {
        toast(pageWords(event.detail && event.detail.elt) || unexpected(), 'danger');
    });

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', ready); } else { ready(); }
})();
