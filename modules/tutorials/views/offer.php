<?php
/*
 * Sinag's offer on a page (#103; owner, 2026-10-27: Sinag presents the tutorials, "in videos and app"): under the top
 * bar, Sinag asks "Gusto mo bang makita kung paano?" with the page's tutorials (core/Tutorials::on_page), each opening its
 * video in the slide-over; Itago hides it on this device for this page (public/js/rpos-tutorials.js, localStorage), and
 * the footer's "Mga tutorial" still has them. Drawn by modules/templates. $rpos_tutorials: the ids, $rpos_current: the page.
 * At most three (the register has seven, #146): then "All tutorials", the Tutorials page.
 */
require_once dirname(__DIR__) . '/Tutorials.php';
\Radiance\Lang::load('rpos_tutorials');
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-tutorials.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-tutorials.js'); ?>" defer></script>
<aside class="rpos-tutorials-offer" data-rpos-tutorials-offer="<?php echo rpos_e((string) $rpos_current); ?>" aria-label="<?php echo rpos_t('rpos_tutorials_title'); ?>" hidden>
    <span class="rpos-tutorials-offer-sun" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-offer-sinag', 'face' => 'info', 'size' => 40]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></span>
    <span class="rpos-tutorials-offer-ask"><?php echo rpos_t('rpos_tutorials_offer'); ?></span>
    <span class="rpos-tutorials-offer-links">
        <?php foreach (array_slice($rpos_tutorials, 0, 3) as $rpos_id) : ?>
            <?php echo Tutorials::link($rpos_id, '<span aria-hidden="true">▶</span> ' . rpos_t(\Radiance\Tutorials::key($rpos_id) . '_title'), 'modal-dlg rpos-tutorials-offer-go'); ?>
        <?php endforeach; ?>
        <?php if (count($rpos_tutorials) > 3) : ?>
            <a class="rpos-tutorials-offer-go rpos-tutorials-offer-more" href="<?php echo rpos_e(rpos_url('tutorials')); ?>"><?php echo rpos_t('rpos_tutorials_offer_more'); ?></a>
        <?php endif; ?>
    </span>
    <button type="button" class="rpos-tutorials-offer-hide" data-rpos-tutorials-hide><?php echo rpos_t('rpos_tutorials_offer_hide'); ?></button>
</aside>
