<?php
/*
 * Phones (#172, #194, modules/phones): what a linked phone is for and how a person links their own (in their Profile),
 * then each of the shop's people with their phone (the model, proven or not, linked and last seen), whoever has one
 * waiting for approval first, with Approve / Reject, and Unlink. The whole width (owner, 2026-10-31: no narrow column).
 * rpos-phones.css. $people (Phones::people), $me (the signed-in person).
 * Radiance Kasama retired (#344, core/Phones::RETIRED): a short note in place of how to link one; the list stays, to
 * read and unlink.
 */
$rpos_retired = \Radiance\Phones::RETIRED;
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-phones.css')); ?>">
<div class="rpos-phones" data-rpos-phones>
    <header class="rpos-phones-head">
        <?php echo rpos_module_icon('phones', ''); ?>
        <div>
            <h1><?php echo rpos_t('rpos_phones_title'); ?></h1>
            <p><?php echo rpos_t($rpos_retired ? 'rpos_phones_retired_lead' : 'rpos_phones_lead'); ?></p>
        </div>
    </header>
    <?php if ($rpos_retired) : ?>
    <div class="rpos-clock-off-card rpos-phones-retired" role="status" data-rpos-phones-retired>
        <p><?php echo rpos_icon('info-sign'); ?><span><?php echo rpos_t('rpos_phones_retired_note'); ?></span></p>
        <p><?php echo rpos_icon('shield-check'); ?><span><?php echo rpos_t('rpos_phones_retired_kept'); ?></span></p>
    </div>
    <?php else : ?>
    <ol class="rpos-phones-how">
        <li><?php echo rpos_t('rpos_phones_how_1'); ?></li>
        <li><?php echo rpos_t('rpos_phones_how_2'); ?></li>
        <li><?php echo rpos_t('rpos_phones_how_3'); ?></li>
    </ol>
    <?php endif; ?>
    <div id="rpos-phones-list"><?php require __DIR__ . '/list.php'; ?></div>
</div>
