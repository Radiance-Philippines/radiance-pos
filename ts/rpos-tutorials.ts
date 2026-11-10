/*
 * Sinag's tutorial offer on a page (#103, modules/tutorials/views/offer.php): shown unless it was hidden on this device
 * for this page (Itago, localStorage), so it never comes back after being put away; the footer's "Mga tutorial" stays.
 */
(function () {
    'use strict';
    var key = function (offer: Element) { return 'rpos-tutorials-hidden:' + offer.getAttribute('data-rpos-tutorials-offer'); };
    var hidden = function (offer: Element) { try { return window.localStorage.getItem(key(offer)) === '1'; } catch (e) { return false; } };
    // a touch screen folds the row into Sinag alone (#246; owner, 2026-11-08: "over load naman sa information ... lalo na
    // sa android tablet", dialog "Sinag's 'Watch how to' row"; rpos-tutorials.css): a tap on him opens it, again folds it.
    // Home's card in its "For you" band stays as it is
    var touch = window.matchMedia ? window.matchMedia('(max-width: 767px), (hover: none) and (pointer: coarse)') : null;
    var folds = function (offer: Element) { return !!touch && touch.matches && !offer.classList.contains('is-card'); };
    var show = function () {
        document.querySelectorAll<HTMLElement>('[data-rpos-tutorials-offer]').forEach(function (offer) {
            offer.hidden = hidden(offer);
            var sun = offer.querySelector('.rpos-tutorials-offer-sun');
            if (!sun || !folds(offer)) { return; }
            var ask = offer.querySelector('.rpos-tutorials-offer-ask');
            sun.removeAttribute('aria-hidden');
            sun.setAttribute('role', 'button');
            sun.setAttribute('tabindex', '0');
            sun.setAttribute('aria-expanded', offer.classList.contains('is-open') ? 'true' : 'false');
            if (ask) { sun.setAttribute('aria-label', ask.textContent.trim()); }
        });
    };
    var fold = function (sun: Element) {
        var offer = sun.closest('[data-rpos-tutorials-offer]');
        if (!offer || !folds(offer)) { return; }
        sun.setAttribute('aria-expanded', offer.classList.toggle('is-open') ? 'true' : 'false');
    };
    document.addEventListener('click', function (e) {
        var sun = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tutorials-offer] .rpos-tutorials-offer-sun');
        if (sun) { fold(sun); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') { return; }
        var sun = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tutorials-offer] .rpos-tutorials-offer-sun[role="button"]');
        if (sun) { e.preventDefault(); fold(sun); }
    });
    document.addEventListener('click', function (e) {
        var hide = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-tutorials-hide]');
        if (!hide) { return; }
        var offer = hide.closest<HTMLElement>('[data-rpos-tutorials-offer]');
        if (!offer) { return; }
        try { window.localStorage.setItem(key(offer), '1'); } catch (err) {}
        offer.hidden = true;
    });
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(show);
}());
