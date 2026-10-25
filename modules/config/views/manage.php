<?php
/*
 * Settings (RadOSPOS views/configs/manage.php): the tabs, the open tab, and the toasts' place (top centre, as
 * $.notifyDefaults placement in RadOSPOS). This module's own CSS and scripts are loaded here, not in the shared layout.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-config.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-config.js'); ?>" defer></script>
<div id="config_page" class="rpos-config"
     data-rpos-base="<?php echo rpos_e(rpos_url()); ?>"
     data-rpos-close="<?php echo rpos_t('common_close'); ?>"
     data-rpos-failed="<?php echo rpos_t('config_saved_unsuccessfully'); ?>"
     data-rpos-jsprintsetup="<?php echo rpos_t('config_jsprintsetup_required'); ?>">
    <?php if (\Radiance\AppConfig::get('rpos_setup_wizard') === '1') : /* the shop's setup check (#95), only where its switch is on */ ?>
        <p class="rpos-setup-open"><a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('setup')); ?>"><?php echo rpos_t('rpos_setup_open_from_settings'); ?></a></p>
    <?php endif; ?>
    <?php require __DIR__ . '/page.php'; ?>
</div>
<div id="rpos_toasts" class="rpos-toasts" aria-live="polite"></div>
