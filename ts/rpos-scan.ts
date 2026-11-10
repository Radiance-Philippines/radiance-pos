/*
 * No scan is lost (#47), at the register and at receivings. Before: a scan's Enter that came while the previous add
 * was still on its way was ignored (HTMX does not send a second request from a form that is busy), and the redraw
 * then wiped what had been typed, so a cashier scanning every few hundred milliseconds on a slow line lost items.
 * Now each Enter takes its code at once (the box is empty again for the next scan), the codes go in a queue, and
 * they are sent one after another, in order; whatever is being typed when the cart redraws stays in the box (with
 * the cursor). An add that fails puts its code back, so nothing disappears silently.
 * Loaded before rpos-sales.js / rpos-receivings.js: this takes the add form's submit first.
 */
(function () {
    'use strict';
    /** The rpos:add-item event's detail (a tile tapped, ts/rpos-tiles.ts): the tile's value */
    interface AddItemDetail {
        code: string;
    }
    /** A live "scan" event's data (modules/api scan: Api.php): the code, the screen it is for, the phone, when (unix s) */
    interface ScanData {
        code: string;
        to: string;
        phone: number;
        at: number;
    }
    /** What was typed in the item box while the cart redraws */
    interface KeptBox {
        value: string;
        focused: boolean;
        start: number | null;
        end: number | null;
    }
    // a code waiting its turn; newItem: the New Item dialog's item (rpos-sales.js puts new_item in the form for its
    // Enter). It goes with its code, so sales/add hears it even when the add waits behind another and is sent after
    // the form's flag is gone (sales/add refuses a new item in Return mode)
    interface Queued { code: string; newItem: boolean }
    var queue: Queued[] = [];
    var busy = false;
    // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
    var guard: number | null = null;
    var form = function () { return document.querySelector<HTMLFormElement>('#rpos-register #add_item_form'); };

    var finish = function () {
        clearTimeout(guard!);
        busy = false;
        pump();
    };

    var pump = function () {
        if (busy || !queue.length || !window.htmx) { return; }
        var f = form();
        if (!f) { queue = []; return; }
        var next = queue.shift()!;
        var code = next.code;
        busy = true;
        f.setAttribute('data-rpos-scan', code);
        // a request that never comes back must not hold the queue
        guard = setTimeout(finish, 30000);
        htmx.ajax('POST', f.getAttribute('hx-post')!, { source: f, target: '#rpos-register', swap: 'innerHTML', values: next.newItem ? { item: code, new_item: '1' } : { item: code } })
            .then(finish, function () { restore(code); finish(); });
    };

    var restore = function (code: string) {
        var box = document.querySelector<HTMLInputElement>('#rpos-register #item');
        if (box && !box.value) { box.value = code; }
    };

    document.addEventListener('submit', function (event) {
        var f = event.target as HTMLFormElement | null;
        if (!f || f.id !== 'add_item_form' || !f.closest('#rpos-register') || !window.htmx) { return; }
        event.preventDefault();
        event.stopImmediatePropagation();
        var box = f.querySelector<HTMLInputElement>('#item');
        var code = box ? box.value.trim() : '';
        // the suggestions close as the item is sent (what rpos-sales.js / rpos-receivings.js did on submit)
        f.querySelectorAll('.rpos-suggest').forEach(function (list) { list.innerHTML = ''; });
        if (box) { box.setAttribute('aria-expanded', 'false'); }
        if (code === '' || (box && code === box.getAttribute('data-rpos-hint'))) { return; }
        box!.value = '';
        queue.push({ code: code, newItem: !!f.querySelector('input[name="new_item"]') });
        pump();
    }, true);

    // a tile tapped in the register's Tiles view (#188, rpos-tiles.js): its value (an item id, "KIT 3") joins the same
    // queue as a scan, so it is added exactly as a picked suggestion is, in order with the scans around it
    document.addEventListener('rpos:add-item', function (event) {
        var code = (event as CustomEvent<AddItemDetail | null>).detail && typeof (event as CustomEvent<AddItemDetail | null>).detail!.code === 'string' ? (event as CustomEvent<AddItemDetail | null>).detail!.code.trim() : '';
        if (code === '' || !form() || !window.htmx) { return; }
        queue.push({ code: code, newItem: false });
        pump();
    });

    // the queued code is the one sent, whatever the box holds by then (the next scan, half typed)
    document.addEventListener('htmx:configRequest', function (event) {
        var elt = event.detail.elt;
        if (elt && elt.id === 'add_item_form' && elt.hasAttribute('data-rpos-scan')) {
            event.detail.parameters.item = elt.getAttribute('data-rpos-scan');
        }
    });
    document.addEventListener('htmx:afterRequest', function (event) {
        var elt = event.detail.elt;
        if (elt && elt.id === 'add_item_form' && elt.hasAttribute('data-rpos-scan') && !event.detail.successful) {
            restore(elt.getAttribute('data-rpos-scan')!);
        }
    });

    // a scan from the person's own phone (#172, modules/api scan): a live "scan" event for them, taken by the screen it
    // is for (the register: to "register"; receiving: to "receiving") into the same queue as a scanner's Enter. Only a
    // visible tab takes it, and only one (a Web Lock named for the event, held a while: two open registers never both
    // add it), and only while it is fresh: one sent more than a minute ago (a tab catching up after it was hidden) is
    // dropped. The age is the server's: the page says the server's time when it was drawn (data-rpos-now).
    var offset: number | null = null;
    var skew = function () {
        if (offset === null) {
            var reg = document.getElementById('rpos-register');
            var now = reg ? parseInt(reg.getAttribute('data-rpos-now')!, 10) : NaN;
            offset = isNaN(now) ? 0 : now - Date.now() / 1000;
        }

        return offset;
    };
    var glow = function () {
        var box = document.querySelector('#rpos-register #item');
        if (!box) { return; }
        box.classList.add('is-phone-scan');
        setTimeout(function () { box!.classList.remove('is-phone-scan'); }, 700);
    };
    document.addEventListener('rpos:live:scan', function (e) {
        var ev: Partial<RposLiveEvent<ScanData>> = (e as CustomEvent<RposLiveEvent<ScanData> | null>).detail || {};
        var data: Partial<ScanData> = ev.data || {};
        var reg = document.getElementById('rpos-register');
        if (!reg || !form() || typeof data.code !== 'string' || data.code === '' || document.visibilityState !== 'visible') { return; }
        if (data.to !== (reg.hasAttribute('data-receivings-url') ? 'receiving' : 'register')) { return; }
        if (typeof data.at === 'number' && Date.now() / 1000 + skew() - data.at > 60) { return; }
        var take = function () { queue.push({ code: data.code!, newItem: false }); pump(); glow(); };
        if (navigator.locks && navigator.locks.request) {
            navigator.locks.request('rpos-phone-scan-' + ev.id, { ifAvailable: true }, function (lock) {
                if (!lock) { return undefined; }
                take();
                return new Promise(function (done) { setTimeout(done, 15000); });
            });
        } else {
            take();
        }
    });

    // what is typed while the cart redraws stays in the box, with its cursor
    var kept: KeptBox | null = null;
    document.addEventListener('htmx:beforeSwap', function (event) {
        var box = document.querySelector<HTMLInputElement>('#rpos-register #item');
        if (!box || event.detail.target !== document.getElementById('rpos-register')) { kept = null; return; }
        kept = box.value ? { value: box.value, focused: document.activeElement === box, start: box.selectionStart, end: box.selectionEnd } : null;
    });
    document.addEventListener('htmx:afterSwap', function (event) {
        if (!kept || event.detail.target !== document.getElementById('rpos-register')) { return; }
        var box = document.querySelector<HTMLInputElement>('#rpos-register #item');
        if (box && !box.value) {
            box.value = kept.value;
            if (kept.focused) {
                box.focus();
                try { box.setSelectionRange(kept.start, kept.end); } catch (e) {}
            }
        }
        kept = null;
    });
})();
