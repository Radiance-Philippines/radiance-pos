<?php
/*
 * Settings: the tabs and the open tab. Its toasts are the one system's (Sinag says
 * them at the top centre: ts/rpos-toast.ts, #108), in the page's own
 * words when a save is refused (data-rpos-failed). This module's own CSS and scripts are loaded here, not in the shared
 * layout.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-config.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-escpos.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-printer.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-config.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-printer-settings.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-spot.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-mesa.js'); ?>" defer></script>
<div id="config_page" class="rpos-config"
     data-rpos-base="<?php echo rpos_e(rpos_url()); ?>"
     data-rpos-failed="<?php echo rpos_t('config_saved_unsuccessfully'); ?>"
     data-rpos-jsprintsetup="<?php echo rpos_t('config_jsprintsetup_required'); ?>">
    <?php if (\Radiance\AppConfig::get('rpos_setup_wizard') === '1' && !empty($can_setup)) : /* the shop's setup check (#95), only where its switch is on; each step by its tabs' rule (core/SettingsTabs::SETUP_STEPS) */ ?>
        <p class="rpos-setup-open"><a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e(rpos_url('setup')); ?>"><?php echo rpos_icon('list-checks'); ?><?php echo rpos_t('rpos_setup_open_from_settings'); ?></a></p>
    <?php endif; ?>
    <?php require __DIR__ . '/page.php'; ?>
</div>
