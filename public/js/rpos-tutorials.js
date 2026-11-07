/*
 * Sinag's tutorial offer on a page (#103, modules/tutorials/views/offer.php): shown unless it was hidden on this device
 * for this page (Itago, localStorage), so it never comes back after being put away; the footer's "Mga tutorial" stays.
 */
(function () {
    'use strict';
    var key = function (offer) { return 'rpos-tutorials-hidden:' + offer.getAttribute('data-rpos-tutorials-offer'); };
    var hidden = function (offer) { try { return window.localStorage.getItem(key(offer)) === '1'; } catch (e) { return false; } };
    var show = function () {
        document.querySelectorAll('[data-rpos-tutorials-offer]').forEach(function (offer) { offer.hidden = hidden(offer); });
    };
    document.addEventListener('click', function (e) {
        var hide = e.target.closest && e.target.closest('[data-rpos-tutorials-hide]');
        if (!hide) { return; }
        var offer = hide.closest('[data-rpos-tutorials-offer]');
        if (!offer) { return; }
        try { window.localStorage.setItem(key(offer), '1'); } catch (err) {}
        offer.hidden = true;
    });
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(show);
}());
