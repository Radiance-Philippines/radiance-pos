<?php
/*
 * Settings > Time clock (#210; owner, 2026-11-02: "only show if the time clock feature is enabled"; his dialog: the
 * switch here, the owner or an admin only, every shop starting off, the demo on). What the time clock is; the switch,
 * saved as it is flipped (POST config/save_clock: a toast and this card again, out of band; a Save button only without
 * scripts); what on shows and off hides; that nothing is deleted; who may change it; while on, the next step and each
 * branch's spot under it (stock_spots.php: here since #328; owner, 2026-11-12: "Move them to Time clock"; they were on
 * the Stock tab, which stays Radiance support's), so a flip shows or hides them with the card. The whole width (owner,
 * 2026-10-31: no narrow column in the middle).
 * $clock_on, $can_clock (false while viewing as one of the shop's people, #130), $oob (a save's answer); the spots':
 * $locations, $spots, $can_spot
 * While phones can't time in (#344, core/TimeClock::PHONES_PAUSED): a short note under the switch, and the phone's line
 * says it's paused; the switch, the spots and what's kept as they are.
 */
use Radiance\TimeClock;

$rpos_on = !empty($clock_on);
?>
<section id="rpos-time-clock" class="rpos-time-clock<?php echo $rpos_on ? ' is-on' : ''; ?>" aria-labelledby="rpos-time-clock-title" data-rpos-time-clock="<?php echo $rpos_on ? 'on' : 'off'; ?>"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <header class="rpos-time-clock-head">
        <?php echo rpos_module_icon('clock', ''); ?>
        <div>
            <h3 id="rpos-time-clock-title"><?php echo rpos_t('rpos_config_clock_title'); ?></h3>
            <p><?php echo rpos_t('rpos_config_clock_lead'); ?></p>
        </div>
    </header>
    <form class="rpos-time-clock-switch-row" action="<?php echo rpos_e(rpos_url('config/save_clock')); ?>" method="post" accept-charset="utf-8"
          hx-post="<?php echo rpos_e(rpos_url('config/save_clock')); ?>" hx-trigger="change" hx-swap="none" hx-disabled-elt="find input[type=checkbox]" data-rpos-time-clock-form>
        <?php echo rpos_csrf_field(); ?>
        <label class="rpos-switch" for="<?php echo rpos_e(TimeClock::SWITCH); ?>">
            <input type="checkbox" role="switch" id="<?php echo rpos_e(TimeClock::SWITCH); ?>" name="<?php echo rpos_e(TimeClock::SWITCH); ?>" value="1"<?php echo $rpos_on ? ' checked' : ''; ?><?php echo empty($can_clock) ? ' disabled' : ''; ?> aria-describedby="rpos-time-clock-explained">
            <span class="rpos-switch-track" aria-hidden="true"><span class="rpos-switch-thumb"></span></span>
            <span class="rpos-switch-label"><?php echo rpos_t('rpos_config_clock_switch'); ?></span>
        </label>
        <span class="rpos-time-clock-state<?php echo $rpos_on ? ' is-on' : ''; ?>" data-rpos-time-clock-state><?php echo rpos_icon($rpos_on ? 'circle-check' : 'eye-off'); ?><?php echo rpos_t($rpos_on ? 'rpos_config_clock_on' : 'rpos_config_clock_off'); ?></span>
        <?php if (!empty($can_clock)) : ?>
        <noscript><button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('save'); ?><?php echo rpos_t('common_submit'); ?></button></noscript>
        <?php endif; ?>
    </form>
    <?php if (empty($can_clock)) : ?>
    <p class="rpos-note" role="note" data-rpos-time-clock-viewing><?php echo rpos_t('rpos_config_clock_viewing'); ?></p>
    <?php endif; ?>
    <?php if (\Radiance\TimeClock::PHONES_PAUSED) : ?>
    <p class="rpos-note rpos-note-warn" role="status" data-rpos-time-clock-paused><?php echo rpos_t('rpos_config_clock_paused'); ?></p>
    <?php endif; ?>
    <div class="rpos-time-clock-grid" id="rpos-time-clock-explained">
        <div class="rpos-time-clock-col">
            <h4><?php echo rpos_icon('circle-check'); ?><?php echo rpos_t('rpos_config_clock_when_on'); ?></h4>
            <ul>
                <li><?php echo rpos_t('rpos_config_clock_on_qr'); ?></li>
                <li><?php echo rpos_t('rpos_config_clock_on_topbar'); ?></li>
                <li><?php echo rpos_t('rpos_config_clock_on_timesheet'); ?></li>
                <li><?php echo rpos_t(\Radiance\TimeClock::PHONES_PAUSED ? 'rpos_config_clock_on_phone_paused' : 'rpos_config_clock_on_phone'); ?></li>
                <li><?php echo rpos_t('rpos_config_clock_on_spots'); ?></li>
            </ul>
        </div>
        <div class="rpos-time-clock-col">
            <h4><?php echo rpos_icon('eye-off'); ?><?php echo rpos_t('rpos_config_clock_when_off'); ?></h4>
            <p><?php echo rpos_t('rpos_config_clock_off_hidden'); ?></p>
            <p class="rpos-time-clock-kept"><?php echo rpos_icon('shield-check'); ?><span><?php echo rpos_t('rpos_config_clock_off_kept'); ?></span></p>
        </div>
    </div>
    <p class="rpos-time-clock-who"><?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_config_clock_who'); ?></span></p>
    <?php if ($rpos_on) : ?>
    <p class="rpos-time-clock-next" data-rpos-time-clock-next>
        <span><?php echo rpos_t('rpos_config_clock_next'); ?></span>
        <a class="tw-btn tw-btn-default tw-btn-sm" href="#rpos-clock-spots"><?php echo rpos_icon('map-pin'); ?><?php echo rpos_t('rpos_config_clock_spots_button'); ?></a>
    </p>
    <?php $oob = false; /* the card's own answer is out of band, never the spots inside it */ require __DIR__ . '/stock_spots.php'; ?>
    <?php endif; ?>
</section>
