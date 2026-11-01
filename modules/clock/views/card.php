<?php
/*
 * The time clock's QR as a card (#202; owner, 2026-11-01: the time clock unattended, on the POS itself): the branch, the
 * time, the QR new every 30 seconds (public/js/rpos-clock.js asks clock/qr), its bar and what to do. On the sign-in page
 * under the form (its own card, #208; shorter on a laptop's short screen, the QR on its left, #209) and in the top bar's
 * Time clock dialog; public/css/rpos-clock.css. $rpos_clock (core/TimeClock::this_pc)
 */
?>
<div class="rpos-clock-card" data-rpos-clock="<?php echo rpos_e(rpos_url('clock/qr')); ?>">
    <p class="rpos-clock-card-title"><span class="glyphicon glyphicon-time" aria-hidden="true"></span> <?php echo rpos_t('rpos_clock_kiosk_title'); ?></p>
    <p class="rpos-clock-card-branch"><?php echo rpos_e($rpos_clock['branch']); ?></p>
    <div class="rpos-clock-card-time" data-rpos-clock-time>&nbsp;</div>
    <div class="rpos-clock-card-qr" data-rpos-qr="" role="img" aria-label="<?php echo rpos_t('rpos_clock_qr_label'); ?>"></div>
    <div class="rpos-clock-card-bar" aria-hidden="true"><span data-rpos-clock-bar style="width: 100%"></span></div>
    <p class="rpos-clock-card-how"><?php echo rpos_t('rpos_clock_kiosk_how'); ?></p>
    <p class="rpos-clock-card-off" data-rpos-clock-off hidden><?php echo rpos_t('rpos_clock_kiosk_off'); ?></p>
</div>
