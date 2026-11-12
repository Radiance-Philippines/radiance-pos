<?php
/*
 * The time clock paused (#344; owner, 2026-11-12: Radiance Kasama decommissioned, "Ngayon na";
 * core/TimeClock::PHONES_PAUSED): in the top bar's Time clock dialog, in place of the QR card (card.php): the same card,
 * the branch, and that phones can't time in until the Radiance POS app for Android has it. No QR, nothing asked of the server (ts/rpos-clock.ts
 * starts only a [data-rpos-clock] card). public/css/rpos-clock.css. $rpos_clock (core/TimeClock::this_pc)
 */
?>
<div class="rpos-clock-card rpos-clock-paused" role="status" data-rpos-clock-paused>
    <p class="rpos-clock-card-title"><span class="glyphicon glyphicon-time" aria-hidden="true"></span> <?php echo rpos_t('rpos_clock_kiosk_title'); ?></p>
    <p class="rpos-clock-card-branch"><?php echo rpos_e($rpos_clock['branch']); ?></p>
    <p class="rpos-clock-paused-title"><?php echo rpos_icon('pause'); ?><?php echo rpos_t('rpos_clock_paused_title'); ?></p>
    <p class="rpos-clock-card-how"><?php echo rpos_t('rpos_clock_paused'); ?></p>
</div>
