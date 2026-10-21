<?php
/*
 * Settings (RadOSPOS views/configs/manage.php): the tabs, the open tab, and the toasts' place (top centre, as
 * $.notifyDefaults placement in RadOSPOS). This module's own CSS and scripts are loaded here, not in the shared layout.
 */
?>
<?php /* a module asset (Trongate serves modules/config/css/ at config_module/css/); it takes no ?v= query */ ?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_url('config_module/css/config.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-config.js'); ?>" defer></script>
<div id="config_page" class="rpos-config"
     data-rpos-base="<?php echo rpos_e(rpos_url()); ?>"
     data-rpos-close="<?php echo rpos_t('common_close'); ?>"
     data-rpos-failed="<?php echo rpos_t('config_saved_unsuccessfully'); ?>"
     data-rpos-jsprintsetup="<?php echo rpos_t('config_jsprintsetup_required'); ?>">
    <?php require __DIR__ . '/page.php'; ?>
</div>
<div id="rpos_toasts" class="rpos-toasts" aria-live="polite"></div>
