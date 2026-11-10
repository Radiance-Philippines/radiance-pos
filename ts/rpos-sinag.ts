/*
 * Sinag's motion (#220, public/css/rpos-sinag-motion.css) pauses while it is off screen: data-away on a Sinag that
 * cannot be seen, so a page with several (the Investigation page's checks) runs only the ones in view. A Sinag the
 * page adds later (htmx) is watched when it comes. Never loaded on the sign-in page, where nothing moves.
 */
(function () {
    'use strict';
    if (!('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
    var seen = new IntersectionObserver(function (list) {
        list.forEach(function (e) {
            if (e.isIntersecting) { e.target.removeAttribute('data-away'); } else { e.target.setAttribute('data-away', ''); }
        });
    }, { rootMargin: '25% 0px' });
    var watch = function (root: Element | null) {
        if (!root || !root.querySelectorAll) { return; }
        if (root.matches && root.matches('.rpos-sinag:not([data-still])')) { seen.observe(root); }
        Array.prototype.forEach.call(root.querySelectorAll('.rpos-sinag:not([data-still])'), function (s: Element) { seen.observe(s); });
    };
    watch(document.documentElement);
    document.addEventListener('htmx:load', function (e) { watch(e.target as Element | null); });
})();
