<?php /* The time clock's page on a PC that isn't one (#173), for anyone who may not set one up. $signed_in */ ?>
<div class="tw-mx-auto tw-max-w-xl tw-p-6">
    <p class="rpos-note" role="status" data-rpos-clock-not-here><?php echo rpos_t('rpos_clock_not_here'); ?></p>
    <?php if (empty($signed_in)) : ?><p><a href="<?php echo rpos_e(rpos_url('login')); ?>"><?php echo rpos_t('rpos_clock_sign_in'); ?></a></p><?php endif; ?>
</div>
