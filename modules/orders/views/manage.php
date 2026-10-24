<?php
/*
 * The orders to suppliers (#77): New order (the Receivings screen in Order mode) and Start from low stock (#78) above
 * the list (modules/table: search, the statuses to show, sort, pages, phone cards); a message left by the last save.
 * @var string $table_html
 * @var array{0: string, 1: string}|null $flash
 */
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-orders.css'); ?>">
<script src="<?php echo rpos_asset('js/rpos-orders.js'); ?>" defer></script>

<div class="rpos-orders">
    <div class="print_hide rpos-orders-bar">
        <h1 class="rpos-orders-title"><?php echo rpos_t('rpos_orders_title'); ?></h1>
        <div class="rpos-orders-actions">
            <a href="<?php echo rpos_e(rpos_url('orders/low_stock')); ?>" class="tw-btn tw-btn-info tw-btn-sm"><span class="glyphicon glyphicon-stats">&nbsp;</span><?php echo rpos_t('rpos_orders_start_low_stock'); ?></a>
            <?php // the Receivings screen in Order mode (a plain form: the mode change answers with the screen) ?>
            <form method="post" action="<?php echo rpos_e(rpos_url('receivings/change_mode')); ?>" class="rpos-orders-inline">
                <?php echo rpos_csrf_field(); ?>
                <input type="hidden" name="mode" value="order">
                <button type="submit" class="tw-btn tw-btn-info tw-btn-sm"><span class="glyphicon glyphicon-plus">&nbsp;</span><?php echo rpos_t('rpos_orders_new'); ?></button>
            </form>
        </div>
    </div>

    <?php if ($flash !== null) : ?>
        <div class="tw-alert tw-alert-<?php echo rpos_e($flash[0]); ?> rpos-orders-flash" role="status"><?php echo rpos_e($flash[1]); ?></div>
    <?php endif; ?>

    <div id="table_holder" class="rpos-orders-list">
        <?php echo $table_html; ?>
    </div>
</div>

<?php echo $dialog_html; ?>
