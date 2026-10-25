<?php /* Reports cannot open: no Reports grant, not this report's grant, or no such report; with $back (#96: a report of
the shop's sales for a person who sees only their own) the way back to the Reports page, where their own are. */ ?>
<?php if (!empty($back)) : ?>
<p class="rpos-report-back phone:tw-mx-2" style="margin: 0 0 10px"><a href="<?php echo rpos_e(rpos_url('reports')); ?>"><span class="glyphicon glyphicon-chevron-left" aria-hidden="true"></span> <?php echo rpos_t('module_reports'); ?></a></p>
<?php endif; ?>
<div class="tw-alert tw-alert-danger tw-pr-[35px] phone:tw-mx-2" role="alert"><?php echo rpos_e($message); ?></div>
