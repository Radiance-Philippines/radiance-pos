<?php /* The cashier cannot open: no sales grant, no branch to sell from (#154, with where to set it for whoever may), or the shop is not on its SQLite file yet */ ?>
<div class="tw-alert tw-alert-danger tw-pr-[35px] phone:tw-mx-2" role="alert"><?php echo rpos_e($message); ?>
<?php if (!empty($link)) { ?> <a class="tw-btn tw-btn-default tw-btn-sm tw-ml-2" href="<?php echo rpos_e($link[0]); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_e($link[1]); ?></a><?php } ?></div>
