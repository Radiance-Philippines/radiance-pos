<?php
/*
 * Sinag's offer on a page (#103; owner, 2026-10-27: Sinag presents the tutorials, "in videos and app"): under the top
 * bar, Sinag says what they show, with the page's own name ("Watch how to use Home" / "Panoorin kung paano gamitin ang
 * Home", rpos_tutorials_offer; #179, owner 2026-10-31 of the old "Gusto mo bang makita kung paano?": "ang alin???"),
 * and the page's tutorials (core/Tutorials::on_page), each opening its video in the slide-over; Itago hides it on this
 * device for this page (public/js/rpos-tutorials.js, localStorage), and the footer's "Mga tutorial" still has them.
 * Drawn by modules/templates; on Home inside its "For you" band instead ($rpos_tutorials_card, modules/home/views/foryou.php).
 * $rpos_tutorials: the ids, $rpos_current: the page, $rpos_page_name: its name (Templates::radiance).
 * At most three (the register has seven, #146): then "All tutorials", the Tutorials page. Every button its icon (#179).
 */
require_once dirname(__DIR__) . '/Tutorials.php';
\Radiance\Lang::load('rpos_tutorials');
$rpos_page_name = (string) ($rpos_page_name ?? '') !== '' ? (string) $rpos_page_name : \Radiance\Lang::line('module_' . $rpos_current);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-tutorials.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-tutorials.js'); ?>" defer></script>
<aside class="rpos-tutorials-offer<?php echo !empty($rpos_tutorials_card) ? ' is-card' : ''; ?>" data-rpos-tutorials-offer="<?php echo rpos_e((string) $rpos_current); ?>" aria-label="<?php echo rpos_t('rpos_tutorials_title'); ?>" hidden>
    <span class="rpos-tutorials-offer-sun" aria-hidden="true"><?php $rpos_sinag = ['face' => 'info', 'size' => 32, 'season' => 'off']; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></span>
    <span class="rpos-tutorials-offer-ask"><?php echo rpos_t('rpos_tutorials_offer', $rpos_page_name); ?></span>
    <span class="rpos-tutorials-offer-links">
        <?php // with Radiance Academy on (core/AcademyPass): each video there, in a new tab (the Academy refuses frames) ?>
        <?php $rpos_academy = \Radiance\AcademyPass::on(); ?>
        <?php foreach (array_slice($rpos_tutorials, 0, 3) as $rpos_id) : ?>
            <?php $rpos_inner = rpos_icon('play') . rpos_t(\Radiance\Tutorials::key($rpos_id) . '_title'); ?>
            <?php echo $rpos_academy ? \Radiance\AcademyPass::link('tutorials/' . $rpos_id, $rpos_inner, 'rpos-tutorials-offer-go') : Tutorials::link($rpos_id, $rpos_inner, 'modal-dlg rpos-tutorials-offer-go'); ?>
        <?php endforeach; ?>
        <?php if (count($rpos_tutorials) > 3) : ?>
            <?php $rpos_inner = rpos_icon('list-video') . rpos_t('rpos_tutorials_offer_more'); ?>
            <?php echo $rpos_academy ? \Radiance\AcademyPass::link('tutorials', $rpos_inner, 'rpos-tutorials-offer-go rpos-tutorials-offer-more') : '<a class="rpos-tutorials-offer-go rpos-tutorials-offer-more" href="' . rpos_e(rpos_url('tutorials')) . '">' . $rpos_inner . '</a>'; ?>
        <?php endif; ?>
    </span>
    <button type="button" class="rpos-tutorials-offer-hide" data-rpos-tutorials-hide><?php echo rpos_icon('eye-off'); ?><?php echo rpos_t('rpos_tutorials_offer_hide'); ?></button>
</aside>
