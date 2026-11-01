<?php /* a draft that cannot open, or an action refused ($message): what happened and the way back */ ?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-drafts.css')); ?>">
<div class="rpos-drafts">
    <div class="tw-alert tw-alert-danger" role="alert"><?php echo rpos_e($message); ?></div>
    <p><a href="<?php echo rpos_e(rpos_url('receiving_drafts')); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_back_to_list'); ?></a></p>
</div>
