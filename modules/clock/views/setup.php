<?php
/*
 * Setting a branch's time clock (#173, modules/clock): what it is, then this PC: the branch it is the time clock of
 * (Open it, Stop), or which branch it should be (Use this PC). Phones are linked on Office > Phones; the branch's spot is
 * set from a phone standing there (the app). $branches, $device (this PC, or null), $key_ok (the shop has its key)
 * While phones can't time in (#344, core/TimeClock::PHONES_PAUSED): that it's paused, in place of the steps; the PC is
 * still set up here.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<div class="rpos-phones" data-rpos-clock-setup>
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('clock', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_clock_title'); ?></h1>
            <p><?php echo rpos_t('rpos_clock_lead'); ?></p>
        </div>
    </header>
    <?php if (\Radiance\TimeClock::PHONES_PAUSED) : ?>
    <div class="rpos-clock-off-card rpos-phones-retired" role="status" data-rpos-clock-paused>
        <p><?php echo rpos_icon('pause'); ?><span><b><?php echo rpos_t('rpos_clock_paused_title'); ?>.</b> <?php echo rpos_t('rpos_clock_paused'); ?></span></p>
        <p><?php echo rpos_icon('shield-check'); ?><span><?php echo rpos_t('rpos_clock_paused_kept'); ?></span></p>
    </div>
    <?php else : ?>
    <ol class="rpos-phones-how">
        <li><?php echo rpos_t('rpos_clock_how_1'); ?></li>
        <li><?php echo rpos_t('rpos_clock_how_2'); ?></li>
        <li><?php echo rpos_t('rpos_clock_how_3'); ?></li>
    </ol>
    <?php endif; ?>
    <?php if (!$key_ok) : ?>
    <p class="rpos-note" role="alert" data-rpos-clock-no-key><?php echo rpos_t('rpos_clock_no_key'); ?></p>
    <?php elseif ($device !== null) : ?>
    <div class="rpos-phones-person">
        <div class="rpos-phones-who"><b><?php echo rpos_t('rpos_clock_this_pc', $branches[$device['location_id']] ?? ''); ?></b><small><?php echo rpos_e($device['name']); ?></small></div>
        <div></div>
        <div class="rpos-phones-actions">
            <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('clock')); ?>"><span class="glyphicon glyphicon-fullscreen" aria-hidden="true"></span> <?php echo rpos_t('rpos_clock_open'); ?></a>
            <form method="post" action="<?php echo rpos_e(rpos_url('clock/stop')); ?>">
                <?php echo rpos_csrf_field(); ?>
                <input type="hidden" name="location_id" value="<?php echo (int) $device['location_id']; ?>">
                <button type="submit" class="tw-btn tw-btn-default tw-btn-sm"><span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?php echo rpos_t('rpos_clock_stop'); ?></button>
            </form>
        </div>
    </div>
    <?php else : ?>
    <form method="post" action="<?php echo rpos_e(rpos_url('clock/use')); ?>" class="rpos-phones-person" data-rpos-clock-use>
        <?php echo rpos_csrf_field(); ?>
        <label class="rpos-phones-who" for="clock_branch"><b><?php echo rpos_t('rpos_clock_branch'); ?></b>
            <select id="clock_branch" name="location_id" class="tw-input">
                <?php foreach ($branches as $rpos_id => $rpos_name) : ?>
                <option value="<?php echo (int) $rpos_id; ?>"><?php echo rpos_e($rpos_name); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="rpos-phones-state" for="clock_name"><small><?php echo rpos_t('rpos_clock_name'); ?></small>
            <input id="clock_name" name="name" class="tw-input" maxlength="80" placeholder="<?php echo rpos_t('rpos_clock_name_example'); ?>">
        </label>
        <div class="rpos-phones-actions">
            <button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><span class="glyphicon glyphicon-time" aria-hidden="true"></span> <?php echo rpos_t('rpos_clock_use'); ?></button>
        </div>
    </form>
    <?php endif; ?>
</div>
