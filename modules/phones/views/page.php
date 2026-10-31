<?php
/*
 * Phones (#172, modules/phones): what a linked phone is for, then each of the shop's people with their phone (the
 * model, proven or not, linked and last seen) and Link a phone / Unlink. Link a phone puts the one-time QR under the
 * person (views/link.php). rpos-phones.css; rpos-qr.js draws the QR. $people (Phones::people).
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<script src="<?php echo rpos_asset('js/lib/qrcode.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-qr.js'); ?>" defer></script>
<div class="rpos-phones" data-rpos-phones>
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('phones', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_phones_title'); ?></h1>
            <p><?php echo rpos_t('rpos_phones_lead'); ?></p>
        </div>
    </header>
    <ol class="rpos-phones-how">
        <li><?php echo rpos_t('rpos_phones_how_1'); ?></li>
        <li><?php echo rpos_t('rpos_phones_how_2'); ?></li>
        <li><?php echo rpos_t('rpos_phones_how_3'); ?></li>
    </ol>
    <div id="rpos-phones-list"><?php require __DIR__ . '/list.php'; ?></div>
</div>
