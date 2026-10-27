<?php
/*
 * One tutorial (#103, Tutorials::show): its video (it plays muted at once and loops, as a GIF would; the controls to
 * pause or go back), its line, and its steps as Sinag says them in it. In the slide-over, or a page of its own ($page).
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
    <video class="rpos-tutorial-video" src="<?php echo rpos_e(rpos_asset($rpos_video)); ?>"<?php echo $rpos_poster !== null ? ' poster="' . rpos_e(rpos_asset($rpos_poster)) . '"' : ''; ?>
           controls autoplay muted loop playsinline preload="metadata" aria-label="<?php echo rpos_t($rpos_key . '_title'); ?>"></video>
    <?php endif; ?>
    <p class="rpos-tutorial-note"><?php echo rpos_t(\Radiance\Tutorials::in_language($id) ? 'rpos_tutorials_video_note' : 'rpos_tutorials_video_note_other'); ?></p>
    <h2 class="rpos-tutorial-steps-title"><?php echo rpos_t('rpos_tutorials_steps'); ?></h2>
    <ol class="rpos-tutorial-steps">
        <?php foreach ($steps as $rpos_step) : ?>
        <li><?php echo rpos_e($rpos_step); ?></li>
        <?php endforeach; ?>
    </ol>
    <p class="rpos-tutorial-all"><a href="<?php echo rpos_e(rpos_url('tutorials')); ?>"><?php echo rpos_t('rpos_tutorials_all'); ?> →</a></p>
</div>
