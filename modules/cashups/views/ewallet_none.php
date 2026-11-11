<?php
/*
 * Cash count with e-wallets on but no wallet at this drawer yet (#212): said, with the way to Settings > E-wallets for
 * whoever may save that tab (core/SettingsTabs, #320: anyone with Settings), who to ask for anyone else.
 * @var bool $can_settings
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-ewallet.css')); ?>">
<div class="rpos-ew rpos-ew-none" id="rpos-ewallet">
    <p><?php echo rpos_icon('wallet'); ?><span><?php echo rpos_t('rpos_ewallet_none_here'); ?></span></p>
    <?php if ($can_settings) : ?>
        <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('config/tab/ewallets')); ?>"><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_ewallet_none_add'); ?></a>
    <?php else : ?>
        <p class="rpos-ew-none-ask"><?php echo rpos_t('rpos_ewallet_none_ask'); ?></p>
    <?php endif; ?>
</div>
