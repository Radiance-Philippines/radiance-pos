/*
 * The free training page (#104, modules/training): taking back a request asks first.
 */
(function () {
    'use strict';
    document.addEventListener('submit', function (e) {
        var form = e.target.closest && e.target.closest('[data-rpos-training-confirm]');
        if (form && !window.confirm(form.getAttribute('data-rpos-training-confirm'))) { e.preventDefault(); }
    });
}());
