<?php
/*
 * The Referrer badge (#171): a soft round medal (no points or rays) in its level's metal with the hand-and-coins icon,
 * and its name, as the Certified Radiance badge is drawn (modules/certification/views/badge.php, rpos-cert.css).
 * $rpos_badge_level: bronze | silver | gold; $rpos_badge_small: true for a chip (people card, chat, Employees);
 * $rpos_badge_dim: a level not reached yet (the Refer & earn page's steps).
 */
$rpos_badge_name = \Radiance\Lang::line('rpos_refer_badge', \Radiance\Lang::line('rpos_refer_level_' . $rpos_badge_level));
?>
<span class="rpos-refer-badge rpos-refer-badge-<?php echo rpos_e($rpos_badge_level); ?><?php echo !empty($rpos_badge_small) ? ' is-small' : ''; ?><?php echo !empty($rpos_badge_dim) ? ' is-dim' : ''; ?>" title="<?php echo rpos_e($rpos_badge_name); ?>" data-rpos-refer-badge="<?php echo rpos_e($rpos_badge_level); ?>">
    <span class="rpos-refer-medal" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo \Radiance\ModuleIcons::ICONS['refer'][1]; ?></svg></span>
    <span class="rpos-refer-badge-name"><?php echo rpos_e($rpos_badge_name); ?></span>
</span>
<?php $rpos_badge_dim = false; ?>
