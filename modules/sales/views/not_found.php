<?php /* A receipt asked for a sale that does not exist; or, with $message, refused (#219: another cashier's held sale) */ ?>
<div class="tw-alert tw-alert-warning tw-pr-[35px] phone:tw-mx-2"><?php echo isset($message) ? rpos_e($message) : rpos_t('rpos_sales_receipt_not_found'); ?></div>
<p class="phone:tw-mx-2"><a class="tw-btn tw-btn-info tw-btn-sm" href="<?php echo rpos_url('sales'); ?>"><span class="glyphicon glyphicon-shopping-cart">&nbsp;</span><?php echo rpos_t('sales_register'); ?></a></p>
