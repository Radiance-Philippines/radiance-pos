<?php
/* The top bar's Time clock (#202): the branch's QR card for 60 seconds, a countdown and Close (public/js/rpos-clock.js) */
?>
<dialog id="rpos-clock-dialog" class="rpos-clock-dialog" aria-label="<?php echo rpos_t('rpos_clock_title'); ?>" data-rpos-clock-dialog>
    <?php require APPPATH . 'modules/clock/views/card.php'; ?>
    <div class="rpos-clock-dialog-foot">
        <p class="rpos-clock-dialog-left" data-rpos-clock-left="<?php echo rpos_t('rpos_clock_dialog_left'); ?>"></p>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" data-rpos-clock-close><span class="glyphicon glyphicon-remove" aria-hidden="true"></span> <?php echo rpos_t('rpos_clock_close'); ?></button>
    </div>
</dialog>
