/*
 * A co-worker's card when their name is hovered (owner, 2026-10-25: "if admin / have permission hover user can pop up
 * name and sales today and send message", #73; a co-worker's sales today only for who sees the shop's sales, #96). A name is marked [data-rpos-person="<id>"] (the stock card's timeline,
 * the notice cards' maker); the card comes from chat/person/<id> (modules/chat/views/person.php), kept a minute.
 * - Only when the page says the person may see cards (<meta name="rpos-person-card">, Employees or Reports); a 403
 *   or 404 shows nothing, and that name is not asked again.
 * - A mouse: hover 350 ms; a touch screen: tap the name (tap again, or anywhere else, to close).
 * - Inside the record dialog the card lives in the dialog (the top layer), so it shows above it; Esc closes the card
 *   first, not the dialog. Send message opens the chat there and closes the card.
 */
(function () {
    'use strict';

    var meta = document.querySelector('meta[name="rpos-person-card"]');
    if (!meta) { return; }
    var base = meta.getAttribute('content') || '';
    /** chat/person/<id>'s card (at: when it came), or none: a 403/404 or a failed fetch */
    type PersonCard = { none: true; html?: undefined; at?: undefined } | { none?: undefined; html: string; at: number };
    var cache: Record<string, PersonCard> = {};
    var card: HTMLDivElement | null = null;
    var owner: Element | null = null;
    // null until set: clearTimeout(null) does nothing (hence the ! at clearTimeout)
    var openTimer: number | null = null;
    var hideTimer: number | null = null;
    var coarse = window.matchMedia('(pointer: coarse)');

    document.documentElement.classList.add('rpos-person-cards');

    var host = function (el: Element): HTMLElement { return el.closest('dialog') || document.body; };

    var close = function () {
        clearTimeout(hideTimer!);
        if (card) { card.remove(); }
        card = null;
        owner = null;
    };

    var soonClose = function () {
        clearTimeout(hideTimer!);
        hideTimer = setTimeout(close, 250);
    };

    var place = function (el: Element) {
        var r = el.getBoundingClientRect();
        var h = host(el);
        var dx = 0;
        var dy = 0;
        // a transformed dialog makes "fixed" relative to itself
        if (h !== document.body) {
            var t = window.getComputedStyle(h).transform;
            if (t && t !== 'none') { var hr = h.getBoundingClientRect(); dx = hr.left; dy = hr.top; }
        }
        var w = card!.offsetWidth;
        var ch = card!.offsetHeight;
        var left = Math.min(Math.max(8, r.left), window.innerWidth - w - 8);
        var top = r.bottom + 6;
        if (top + ch > window.innerHeight - 8) { top = Math.max(8, r.top - ch - 6); }
        card!.style.left = (left - dx) + 'px';
        card!.style.top = (top - dy) + 'px';
    };

    var load = function (id: string): Promise<PersonCard> {
        var c = cache[id];
        if (c && (c.none || Date.now() - c.at < 60000)) { return Promise.resolve(c); }
        return fetch(base + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'HX-Request': 'true' } })
            .then(function (res): PersonCard | Promise<PersonCard> {
                if (!res.ok) { cache[id] = { none: true }; return cache[id]; }
                return res.text().then(function (html) { cache[id] = { html: html, at: Date.now() }; return cache[id]; });
            })
            .catch(function (): PersonCard { return { none: true }; });
    };

    var open = function (el: Element) {
        var id = el.getAttribute('data-rpos-person');
        if (!id || id === '0') { return; }
        load(id).then(function (c) {
            if (c.none || !el.isConnected) { return; }
            close();
            card = document.createElement('div');
            card.className = 'rpos-person-pop';
            // our own endpoint's HTML, every value escaped there
            card.innerHTML = c.html;
            host(el).appendChild(card);
            owner = el;
            if (window.htmx) { window.htmx.process(card); }
            place(el);
            card.addEventListener('mouseenter', function () { clearTimeout(hideTimer!); });
            card.addEventListener('mouseleave', soonClose);
        });
    };

    document.addEventListener('mouseover', function (e) {
        if (coarse.matches || !(e.target as Element).closest) { return; }
        var el = (e.target as Element).closest('[data-rpos-person]');
        if (!el) { return; }
        clearTimeout(hideTimer!);
        if (el === owner) { return; }
        clearTimeout(openTimer!);
        openTimer = setTimeout(function () { open(el!); }, 350);
    });
    document.addEventListener('mouseout', function (e) {
        if (coarse.matches || !(e.target as Element).closest) { return; }
        var el = (e.target as Element).closest('[data-rpos-person]');
        if (!el || (e.relatedTarget && el.contains(e.relatedTarget as Node))) { return; }
        clearTimeout(openTimer!);
        if (el === owner) { soonClose(); }
    });
    document.addEventListener('click', function (e) {
        if (!(e.target as Element).closest) { return; }
        var el = (e.target as Element).closest('[data-rpos-person]');
        if (el) {
            if (owner === el) { close(); } else { clearTimeout(openTimer!); open(el); }
            return;
        }
        if (!card) { return; }
        if (!card.contains(e.target as Node)) { close(); return; }
        // Send message opens the chat in the dialog: the card's work is done
        if ((e.target as Element).closest('[data-rpos-dialog]')) { setTimeout(close, 0); }
    });
    document.addEventListener('rpos-dialog-esc', function (e) {
        if (card) { e.preventDefault(); close(); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && card && !card.closest('dialog')) { close(); }
    });
    // anything that moves the name away closes the card
    window.addEventListener('scroll', function () { if (card) { close(); } }, true);
    window.addEventListener('resize', function () { if (card) { close(); } });
    document.addEventListener('htmx:beforeSwap', function () { if (card) { close(); } });
})();
