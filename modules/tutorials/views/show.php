<?php
/*
 * One tutorial (#103, Tutorials::show): its video (it plays once with Sinag's voice, #145; the controls to pause or go
 * back), its line, and its steps as Sinag says them in it. In the slide-over, or a page of its own ($page). Picked up
 * where the person stopped, Watched said, and Next after it (#224).
 * $id, $steps, $resume (the second reached, 0 none), $watched (bool), $next (the tutorial after it, or null)
 */
$rpos_key = \Radiance\Tutorials::key($id);
$rpos_video = \Radiance\Tutorials::video($id);
$rpos_poster = \Radiance\Tutorials::poster($id);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-tutorials.css')); ?>">
<div class="rpos-tutorial<?php echo !empty($page) ? ' is-page' : ''; ?>" data-rpos-tutorial="<?php echo rpos_e($id); ?>">
    <?php if (!empty($page)) : ?>
        <h1 class="rpos-tutorial-title"><?php echo rpos_t($rpos_key . '_title'); ?></h1>
    <?php endif; ?>
    <p class="rpos-tutorial-lead"><?php echo rpos_t($rpos_key . '_lead'); ?><?php if (!empty($watched)) : ?> <span class="rpos-tutorials-chip is-watched" data-rpos-tutorial-watched><?php echo rpos_icon('ok'); ?><?php echo rpos_t('rpos_tutorials_watched'); ?></span><?php endif; ?></p>
    <?php if ($rpos_video !== null) : ?>
    <?php if (\Radiance\Tutorials::voiced($id)) : ?>
    <?php
    // #224: picked up where the person stopped ($resume), and the next tutorial in their list ($next)
    $rpos_resume = (float) ($resume ?? 0.0);
    $rpos_next = isset($next) && is_string($next) ? $next : null;
    $rpos_next_poster = $rpos_next !== null ? \Radiance\Tutorials::poster($rpos_next) : null;
    ?>
    <div class="rpos-tutorial-stage">
        <video class="rpos-tutorial-video" src="<?php echo rpos_e(rpos_asset($rpos_video)); ?>"<?php echo $rpos_poster !== null ? ' poster="' . rpos_e(rpos_asset($rpos_poster)) . '"' : ''; ?>
               controls playsinline preload="auto" data-rpos-tutorial-play aria-label="<?php echo rpos_t($rpos_key . '_title'); ?>"
               data-rpos-tutorial-resume="<?php echo rpos_e((string) $rpos_resume); ?>" data-rpos-tutorial-progress="<?php echo rpos_e(rpos_url('tutorials/progress/' . $id)); ?>"></video>
        <?php // after the video: Next, playing by itself in 5 s unless cancelled (owner's dialog, 2026-11-07); or the last one ?>
        <div class="rpos-tutorial-next" hidden data-rpos-tutorial-next role="status" aria-live="polite">
            <?php if ($rpos_next !== null) : ?>
            <span class="rpos-tutorial-next-label"><?php echo rpos_t('rpos_tutorials_next'); ?></span>
            <span class="rpos-tutorial-next-card">
                <?php if ($rpos_next_poster !== null) : ?><img src="<?php echo rpos_e(rpos_asset($rpos_next_poster)); ?>" alt="" width="160" height="90" decoding="async"><?php endif; ?>
                <strong><?php echo rpos_t(\Radiance\Tutorials::key($rpos_next) . '_title'); ?></strong>
            </span>
            <span class="rpos-tutorial-next-in" data-rpos-tutorial-next-in data-text="<?php echo rpos_t('rpos_tutorials_next_in'); ?>"></span>
            <span class="rpos-tutorial-next-actions">
                <?php echo Tutorials::link($rpos_next, rpos_icon('play') . rpos_t('rpos_tutorials_next_now'), 'modal-dlg tw-btn tw-btn-primary rpos-tutorial-next-go'); ?>
                <button type="button" class="tw-btn tw-btn-default" data-rpos-tutorial-next-cancel><?php echo rpos_icon('remove'); ?><?php echo rpos_t('rpos_tutorials_next_cancel'); ?></button>
            </span>
            <?php else : ?>
            <span class="rpos-tutorial-next-last"><?php echo rpos_icon('ok'); ?><?php echo rpos_t('rpos_tutorials_last'); ?></span>
            <?php endif; ?>
        </div>
    </div>
    <p class="rpos-tutorial-resumed" hidden data-rpos-tutorial-resumed>
        <span data-text="<?php echo rpos_t('rpos_tutorials_resumed'); ?>"></span>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" data-rpos-tutorial-restart><?php echo rpos_icon('rotate-ccw'); ?><?php echo rpos_t('rpos_tutorials_restart'); ?></button>
    </p>
    <button type="button" class="rpos-tutorial-unmute" hidden data-rpos-tutorial-unmute><?php echo rpos_icon('volume-2'); ?><?php echo rpos_t('rpos_tutorials_unmute'); ?></button>
    <script>
    // Sinag's voice (#145; owner, 2026-10-28: "make sinag speak???", dialog: voice on when opened, plays once): the
    // tutorial was opened by a tap, so it starts with its sound; a browser that still refuses sound plays it muted
    // with a button to turn the voice on. Never looped; closing the slide-over stops it (public/js/rpos-dialog.js).
    // #224 (owner, 2026-11-07: "walang indication kung watched na. or san sya huling natapos", "walang next?"): it picks
    // up where the person stopped (kept per person: a shop's PC is shared), saves the place while it plays, on a pause
    // and when it is closed, forgets it at the end, and then offers the next tutorial, playing it in 5 s unless cancelled.
    (function () {
        var root = document.currentScript && document.currentScript.parentNode;
        var v = root && root.querySelector('[data-rpos-tutorial-play]');
        if (!v) { return; }
        var b = root.querySelector('[data-rpos-tutorial-unmute]');
        var meta = document.querySelector('meta[name="csrf-token"]');
        var token = meta ? meta.getAttribute('content') : '';
        var resume = parseFloat(v.getAttribute('data-rpos-tutorial-resume') || '0') || 0;
        var clock = function (t) { t = Math.max(0, Math.floor(t)); return Math.floor(t / 60) + ':' + ('0' + (t % 60)).slice(-2); };
        var saved = -1;
        var save = function (seconds, leaving) {
            seconds = Math.max(0, Math.round(seconds * 10) / 10);
            if (seconds !== 0 && Math.abs(seconds - saved) < 1) { return; }
            saved = seconds;
            var body = new URLSearchParams();
            body.set('seconds', String(seconds));
            body.set('csrf_token', token);
            fetch(v.getAttribute('data-rpos-tutorial-progress'), { method: 'POST', credentials: 'same-origin', keepalive: !!leaving, headers: { 'X-CSRF-Token': token, 'HX-Request': 'true' }, body: body }).catch(function () {});
        };
        var start = function () {
            v.muted = false;
            var p = v.play();
            if (p && p.catch) {
                p.catch(function () {
                    v.muted = true;
                    v.play().catch(function () {});
                    if (b) { b.hidden = false; }
                });
            }
        };
        var note = root.querySelector('[data-rpos-tutorial-resumed]');
        if (resume > 0) {
            var seek = function () {
                if (v.duration && resume < v.duration - 3) {
                    v.currentTime = resume;
                    saved = resume;
                    if (note) { var t = note.querySelector('[data-text]'); t.textContent = t.getAttribute('data-text').replace('%1', clock(resume)); note.hidden = false; }
                }
                start();
            };
            if (v.readyState >= 1) { seek(); } else { v.addEventListener('loadedmetadata', seek, { once: true }); }
        } else {
            start();
        }
        if (b) { b.addEventListener('click', function () { v.muted = false; v.play().catch(function () {}); b.hidden = true; }); }
        var restart = root.querySelector('[data-rpos-tutorial-restart]');
        if (restart) { restart.addEventListener('click', function () { v.currentTime = 0; save(0); if (note) { note.hidden = true; } v.play().catch(function () {}); }); }
        // the place, kept while it plays (every 5 s), on a pause (closing the slide-over pauses it) and on leaving
        var last = resume;
        v.addEventListener('timeupdate', function () { if (!v.ended && Math.abs(v.currentTime - last) >= 5) { last = v.currentTime; save(v.currentTime); } });
        v.addEventListener('pause', function () { if (!v.ended && v.currentTime > 0) { save(v.currentTime); } });
        var leave = function () {
            if (!v.isConnected) { window.removeEventListener('pagehide', leave); return; }
            if (!v.ended && v.currentTime > 0) { save(v.currentTime, true); }
        };
        window.addEventListener('pagehide', leave);
        // Next (#224): in 5 s by itself, or now; Cancel keeps it here
        var next = root.querySelector('[data-rpos-tutorial-next]');
        var go = next && next.querySelector('.rpos-tutorial-next-go');
        var timer = null;
        var stop = function () { if (timer) { clearInterval(timer); timer = null; } var t = next && next.querySelector('[data-rpos-tutorial-next-in]'); if (t) { t.textContent = ''; } };
        var cancel = next && next.querySelector('[data-rpos-tutorial-next-cancel]');
        if (cancel) { cancel.addEventListener('click', function () { stop(); cancel.hidden = true; }); }
        v.addEventListener('play', function () { stop(); if (next) { next.hidden = true; } });
        v.addEventListener('ended', function () {
            save(0);
            if (note) { note.hidden = true; }
            // Certified Radiance (#162): watched to its end, most of it really played (skipping to the end does not count)
            var played = 0;
            for (var i = 0; i < v.played.length; i++) { played += v.played.end(i) - v.played.start(i); }
            if (v.duration && played / v.duration >= <?php echo \Radiance\Certification::PLAYED; ?>) {
                fetch(<?php echo json_encode(rpos_url('certification/watched/' . $id)); ?>, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': token, 'HX-Request': 'true' } }).catch(function () {});
            }
            if (!next) { return; }
            next.hidden = false;
            if (!go) { return; }
            if (cancel) { cancel.hidden = false; }
            var left = 5;
            var t = next.querySelector('[data-rpos-tutorial-next-in]');
            var tick = function () {
                if (!v.isConnected) { stop(); return; }
                if (left <= 0) { stop(); go.click(); return; }
                if (t) { t.textContent = t.getAttribute('data-text').replace('%1', String(left)); }
                left--;
            };
            tick();
            timer = setInterval(tick, 1000);
        });
    }());
    </script>
    <?php else : ?>
    <?php // a video without Sinag's voice yet: as before, muted and looped like a GIF ?>
    <video class="rpos-tutorial-video" src="<?php echo rpos_e(rpos_asset($rpos_video)); ?>"<?php echo $rpos_poster !== null ? ' poster="' . rpos_e(rpos_asset($rpos_poster)) . '"' : ''; ?>
           controls autoplay muted loop playsinline preload="metadata" aria-label="<?php echo rpos_t($rpos_key . '_title'); ?>"></video>
    <?php endif; ?>
    <?php endif; ?>
    <p class="rpos-tutorial-note"><?php echo rpos_t(\Radiance\Tutorials::in_language($id) ? 'rpos_tutorials_video_note' : 'rpos_tutorials_video_note_other'); ?></p>
    <h2 class="rpos-tutorial-steps-title"><?php echo rpos_t('rpos_tutorials_steps'); ?></h2>
    <ol class="rpos-tutorial-steps">
        <?php foreach ($steps as $rpos_step) : ?>
        <li><?php echo rpos_e($rpos_step); ?></li>
        <?php endforeach; ?>
    </ol>
    <p class="rpos-tutorial-all"><a href="<?php echo rpos_e(rpos_url('tutorials')); ?>"><?php echo rpos_icon('list-video'); ?><?php echo rpos_t('rpos_tutorials_all'); ?></a></p>
</div>
