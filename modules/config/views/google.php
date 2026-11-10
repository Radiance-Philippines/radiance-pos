<?php
/*
 * Settings > Integrations > Google sign-in (core/Google; the owner's answer: on at release, Radiance support may turn it
 * off for a shop, always off on the demo). The switch, saved as it is flipped (POST config/save_google: Radiance
 * support only, as every Settings save, core/Support::SYSTEM_ONLY; a toast and this card again, out of band); what it
 * does; when the server has no Google keys yet (run/keys/google-oauth.json), that nothing of it shows; the demo's note.
 * $google_on (the switch), $google_configured, $google_demo, $can_google, $oob (a save's answer)
 */
use Radiance\Google;

$rpos_on = !empty($google_on);
?>
<section id="rpos-config-google" class="rpos-time-clock<?php echo $rpos_on ? ' is-on' : ''; ?> tw-mt-6" aria-labelledby="rpos-config-google-title" data-rpos-config-google="<?php echo $rpos_on ? 'on' : 'off'; ?>"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <header class="rpos-time-clock-head">
        <?php echo rpos_icon('log-in'); ?>
        <div>
            <h3 id="rpos-config-google-title"><?php echo rpos_t('rpos_google_config_title'); ?></h3>
            <p><?php echo rpos_t('rpos_google_config_lead'); ?></p>
        </div>
    </header>
    <form class="rpos-time-clock-switch-row" action="<?php echo rpos_e(rpos_url('config/save_google')); ?>" method="post" accept-charset="utf-8"
          hx-post="<?php echo rpos_e(rpos_url('config/save_google')); ?>" hx-trigger="change" hx-swap="none" hx-disabled-elt="find input[type=checkbox]" data-rpos-config-google-form>
        <?php echo rpos_csrf_field(); ?>
        <label class="rpos-switch" for="<?php echo rpos_e(Google::SWITCH); ?>">
            <input type="checkbox" role="switch" id="<?php echo rpos_e(Google::SWITCH); ?>" name="<?php echo rpos_e(Google::SWITCH); ?>" value="1"<?php echo $rpos_on ? ' checked' : ''; ?><?php echo empty($can_google) || !empty($google_demo) ? ' disabled' : ''; ?>>
            <span class="rpos-switch-track" aria-hidden="true"><span class="rpos-switch-thumb"></span></span>
            <span class="rpos-switch-label"><?php echo rpos_t('rpos_google_config_switch'); ?></span>
        </label>
        <span class="rpos-time-clock-state<?php echo $rpos_on ? ' is-on' : ''; ?>"><?php echo rpos_icon($rpos_on ? 'circle-check' : 'eye-off'); ?><?php echo rpos_t($rpos_on ? 'rpos_google_config_on' : 'rpos_google_config_off'); ?></span>
        <?php if (!empty($can_google) && empty($google_demo)) : ?>
        <noscript><button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('save'); ?><?php echo rpos_t('common_submit'); ?></button></noscript>
        <?php endif; ?>
    </form>
    <?php if (!empty($google_demo)) : ?>
    <p class="rpos-note" role="note" data-rpos-config-google-demo><?php echo rpos_t('rpos_google_config_demo'); ?></p>
    <?php elseif (empty($google_configured)) : ?>
    <p class="rpos-note" role="note" data-rpos-config-google-not-set><?php echo rpos_t('rpos_google_config_not_set'); ?></p>
    <?php endif; ?>
</section>
