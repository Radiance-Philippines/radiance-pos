/*
 * Every loading state is Sinag (#241, public/css/rpos-loading.css): the placeholders the server draws while a part of the
 * page comes (a list's loading veil, Home's panels and cards, the register's tiles, an inline figure, a cart line on its
 * way) get one Sinag in their middle, from the layout's <template id="rpos-loading-sinag"> (-sm for a small one), now
 * and whenever one is added to the page. The client's own skeletons are rpos-motion.js skeleton(), which returns him
 * directly. His rays turn at 14°/s; with less motion he is still; he never takes a tap.
 */
(function () {
    'use strict';
    // a placeholder the server drew (rposLoading: it has its Sinag)
    type Host = HTMLElement & { rposLoading?: boolean };
    var HOSTS = '.fixed-table-loading, .rpos-home-panel-skeleton, .rpos-home-card-loading, .rpos-tiles-skeleton, .rpos-skeleton-inline, '
        + 'tbody.rpos-skeleton-line > tr:first-child > td:first-child, .rpos-skeleton-more';
    var art = function (small?: boolean) {
        var t = document.getElementById(small ? 'rpos-loading-sinag-sm' : 'rpos-loading-sinag') as HTMLTemplateElement | null;
        return t && t.content ? document.importNode(t.content, true) : null;
    };
    window.rposLoadingSinag = function (small) {
        var piece = art(small);
        if (!piece) { return null; }
        var wrap = document.createElement('span');
        wrap.className = 'rpos-loading' + (small ? ' is-small' : '');
        wrap.setAttribute('aria-hidden', 'true');
        wrap.appendChild(piece);
        return wrap;
    };
    var dress = function (host: Host) {
        if (!host || host.rposLoading) { return; }
        host.rposLoading = true;
        for (var i = 0; i < host.children.length; i++) { if (host.children[i].classList.contains('rpos-loading')) { return; } }
        var small = host.classList.contains('rpos-skeleton-inline') || (host.offsetHeight > 0 && host.offsetHeight < 64);
        var sun = window.rposLoadingSinag(small);
        if (!sun) { return; }
        if (window.getComputedStyle(host).position === 'static') { host.classList.add('rpos-loading-host'); }
        host.appendChild(sun);
    };
    var scan = function (root: Node | null) {
        if (!root || root.nodeType !== 1) { return; }
        if ((root as Element).matches && (root as Element).matches(HOSTS)) { dress(root as Host); }
        Array.prototype.forEach.call((root as Element).querySelectorAll(HOSTS), dress);
    };
    var start = function () {
        scan(document.body);
        if (typeof MutationObserver === 'function') {
            new MutationObserver(function (records) {
                records.forEach(function (r) { Array.prototype.forEach.call(r.addedNodes, scan); });
            }).observe(document.body, { childList: true, subtree: true });
        }
    };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
