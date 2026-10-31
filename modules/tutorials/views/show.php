<?php
/*
 * One tutorial (#103, Tutorials::show): its video (it plays once with Sinag's voice, #145; the controls to pause or go
 * back), its line, and its steps as Sinag says them in it. In the slide-over, or a page of its own ($page).
 * $id, $steps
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
    <p class="rpos-tutorial-lead"><?php echo rpos_t($rpos_key . '_lead'); ?></p>
    <?php if ($rpos_video !== null) : ?>
    <?php if (\Radiance\Tutorials::voiced($id)) : ?>
    <video class="rpos-tutorial-video" src="<?php echo rpos_e(rpos_asset($rpos_video)); ?>"<?php echo $rpos_poster !== null ? ' poster="' . rpos_e(rpos_asset($rpos_poster)) . '"' : ''; ?>
           controls playsinline preload="auto" data-rpos-tutorial-play aria-label="<?php echo rpos_t($rpos_key . '_title'); ?>"></video>
    <button type="button" class="rpos-tutorial-unmute" hidden data-rpos-tutorial-unmute><?php echo rpos_icon('volume-2'); ?><?php echo rpos_t('rpos_tutorials_unmute'); ?></button>
    <script>
    // Sinag's voice (#145; owner, 2026-10-28: "make sinag speak???", dialog: voice on when opened, plays once): the
    // tutorial was opened by a tap, so it starts with its sound; a browser that still refuses sound plays it muted
    // with a button to turn the voice on. Never looped; closing the slide-over stops it (public/js/rpos-dialog.js).
    (function () {
        var v = document.currentScript && document.currentScript.parentNode.querySelector('[data-rpos-tutorial-play]');
        var b = v && v.parentNode.querySelector('[data-rpos-tutorial-unmute]');
        if (!v) { return; }
        v.muted = false;
        var p = v.play();
        if (p && p.catch) {
            p.catch(function () {
                v.muted = true;
                v.play().catch(function () {});
                if (b) { b.hidden = false; }
            });
        }
        if (b) { b.addEventListener('click', function () { v.muted = false; v.play().catch(function () {}); b.hidden = true; }); }
        // Certified Radiance (#162): watched to its end, most of it really played (skipping to the end does not count)
        v.addEventListener('ended', function () {
            var played = 0;
            for (var i = 0; i < v.played.length; i++) { played += v.played.end(i) - v.played.start(i); }
            if (!v.duration || played / v.duration < <?php echo \Radiance\Certification::PLAYED; ?>) { return; }
            var meta = document.querySelector('meta[name="csrf-token"]');
            fetch(<?php echo json_encode(rpos_url('certification/watched/' . $id)); ?>, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': meta ? meta.getAttribute('content') : '', 'HX-Request': 'true' } }).catch(function () {});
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
