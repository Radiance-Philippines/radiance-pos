/*
 * The footer's sun looks at the mouse (owner, 2026-10-24: "follow mouse movements"): its eyes and face turn toward the
 * pointer and the sun leans a little after it; on a touch screen it looks at the last tap; it settles back when the
 * mouse leaves the window. Nothing moves for a person who asked for less motion.
 */
(function () {
    'use strict';
    var sun = document.querySelector('[data-rpos-sinag]');
    if (!sun || window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
    var body = sun.querySelector<HTMLElement>('.rpos-sinag-body')!;
    var face = sun.querySelector<HTMLElement>('.rpos-sinag-face')!;
    var eyes = sun.querySelector<HTMLElement>('.rpos-sinag-eyes')!;
    var frame: number | null = null, x: number | null = null, y: number | null = null;

    var look = function () {
        frame = null;
        if (x === null) {
            body.style.transform = face.style.transform = eyes.style.transform = '';
            return;
        }
        var box = sun!.getBoundingClientRect();
        var dx = x - (box.left + box.width / 2), dy = y! - (box.top + box.height / 2);
        var far = Math.max(1, Math.sqrt(dx * dx + dy * dy));
        // how strongly it turns: full once the pointer is a few suns away, gentle when it is close
        var pull = Math.min(1, far / (box.width * 3));
        var ux = dx / far * pull, uy = dy / far * pull;
        eyes.style.transform = 'translate(' + (ux * 2.4).toFixed(2) + 'px,' + (uy * 2.2).toFixed(2) + 'px)';
        face.style.transform = 'translate(' + (ux * 1.6).toFixed(2) + 'px,' + (uy * 1.4).toFixed(2) + 'px)';
        body.style.transform = 'rotate(' + (ux * 8).toFixed(2) + 'deg) translate(' + (ux * 1.2).toFixed(2) + 'px,' + (uy * 0.8).toFixed(2) + 'px)';
    };
    var follow = function (cx: number | null, cy: number | null) {
        x = cx; y = cy;
        if (frame === null) { frame = requestAnimationFrame(look); }
    };
    document.addEventListener('pointermove', function (e) { if (e.pointerType === 'mouse') { follow(e.clientX, e.clientY); } }, { passive: true });
    document.addEventListener('pointerdown', function (e) { if (e.pointerType !== 'mouse') { follow(e.clientX, e.clientY); } }, { passive: true });
    document.documentElement.addEventListener('mouseleave', function () { follow(null, null); });
    window.addEventListener('blur', function () { follow(null, null); });
})();
