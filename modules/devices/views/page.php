<?php
/*
 * Devices (radiance-pos-apps#6, modules/devices): what a paired PC is for and how one is paired (a code from here, typed
 * in the app's setup), Pair a PC, then each device with its key, its last sync and its problems, and Unpair. The whole
 * width (owner, 2026-10-31: no narrow column). rpos-devices.css. $devices (Devices::devices), $code (null here).
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-devices.css')); ?>">
<div class="rpos-phones rpos-devices" data-rpos-phones data-rpos-devices>
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('devices', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_devices_title'); ?></h1>
            <p><?php echo rpos_t('rpos_devices_lead'); ?></p>
        </div>
    </header>
    <ol class="rpos-phones-how">
        <li><?php echo rpos_t('rpos_devices_how_1'); ?></li>
        <li><?php echo rpos_t('rpos_devices_how_2'); ?></li>
        <li><?php echo rpos_t('rpos_devices_how_3'); ?></li>
    </ol>
    <div id="rpos-devices-list" aria-live="polite"><?php require __DIR__ . '/list.php'; ?></div>
</div>
