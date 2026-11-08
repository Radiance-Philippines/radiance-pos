<?php
/*
 * The shop's time clock is off (#210; owner, 2026-11-02: "only show if the time clock feature is enabled"): what a
 * time-clock page (the timesheet, the time-clock PC's page and its setup) says instead, never a blank page. What off
 * means and that past clock-ins are kept; the system user ($can_turn_on: Settings are its alone, core/Support::
 * SYSTEM_ONLY) gets the button to the switch, Settings > Time clock; anyone else is told to ask Radiance support. rpos-phones.css's head, as the clock's pages.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<div class="rpos-phones rpos-clock-off" data-rpos-clock-off-page>
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('clock', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_clock_title'); ?></h1>
            <p><?php echo rpos_t('rpos_clock_off_lead'); ?></p>
        </div>
    </header>
    <div class="rpos-clock-off-card" role="status">
        <p class="rpos-clock-off-what"><?php echo rpos_icon('eye-off'); ?><span><?php echo rpos_t('rpos_clock_off_what'); ?></span></p>
        <?php if (!empty($can_turn_on)) : ?>
        <p class="rpos-clock-off-how"><?php echo rpos_t('rpos_clock_off_owner'); ?></p>
        <p class="rpos-clock-off-actions">
            <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('config/tab/clock')); ?>" data-rpos-clock-turn-on><?php echo rpos_icon('power'); ?><?php echo rpos_t('rpos_clock_off_turn_on'); ?></a>
        </p>
        <?php else : ?>
        <p class="rpos-clock-off-how" data-rpos-clock-off-ask><?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_clock_off_ask'); ?></span></p>
        <?php endif; ?>
    </div>
</div>
