<?php
/*
 * The top bar's clock (modules/templates/views/radiance.php). On the PC the owner or an admin set as a branch's time clock
 * (#430; #202 put it on top bars too) it is the Time clock: a tap shows the branch's QR for a minute (modules/clock/views/dialog.php,
 * ts/rpos-clock.ts), for whoever times in or out while someone is signed in here; a seventh top-bar button would
 * not fit a tablet. $rpos_clock (core/TimeClock::this_pc, or null), $rpos_now
 */
?>
<<?php echo !empty($rpos_clock) ? 'button type="button" class="radiance-topbar-clock rpos-clock-link" data-rpos-clock-open="rpos-clock-dialog" title="' . rpos_t('rpos_clock_button') . '" aria-label="' . rpos_t('rpos_clock_button') . '"' : 'div class="radiance-topbar-clock"'; ?>>
    <span class="glyphicon glyphicon-time" aria-hidden="true"></span>
    <span id="liveclock" data-format="<?php echo rpos_e(\Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i:s A')); ?>"><?php echo rpos_e($rpos_now); ?></span>
    <?php if (!empty($rpos_clock)) : ?><span class="rpos-clock-link-label"><?php echo rpos_t('rpos_clock_button'); ?></span><?php endif; ?>
</<?php echo !empty($rpos_clock) ? 'button' : 'div'; ?>>
