<?php
/*
 * Start from Low stock (owner, 2026-10-25: "Start from Low stock", "pls use historical data in-order to help our
 * clients generate smart order no overstock no understock."; #78): the settings (location, the sales window, lead time,
 * days of cover, which supplier), then what to order (views/low_stock_rows.php, drawn again by HTMX when a setting
 * changes), each line ticked with its quantity and why, by supplier; Create orders makes one order per supplier.
 * The settings form and the lines form are apart, so Enter in a setting only redraws the lines.
 */
use Radiance\Lang;

$s = $settings;
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/lib/bootstrap-select.min.css'); ?>">
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-orders.css'); ?>">
<script src="<?php echo rpos_asset('js/rpos-picker.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-orders.js'); ?>" defer></script>

<div class="rpos-orders rpos-suggest-page">
    <div class="print_hide rpos-orders-bar">
        <h1 class="rpos-orders-title"><?php echo rpos_t('rpos_orders_low_stock_title'); ?></h1>
        <div class="rpos-orders-actions">
            <a href="<?php echo rpos_e(rpos_url('orders')); ?>" class="tw-btn tw-btn-default tw-btn-sm"><span class="glyphicon glyphicon-list-alt">&nbsp;</span><?php echo rpos_t('rpos_orders_title'); ?></a>
        </div>
    </div>
    <p class="rpos-suggest-intro"><?php echo rpos_t('rpos_orders_low_stock_intro'); ?></p>

    <?php if ($flash !== null) : ?>
        <div class="tw-alert tw-alert-<?php echo rpos_e($flash[0]); ?> rpos-orders-flash" role="status"><?php echo rpos_e($flash[1]); ?></div>
    <?php endif; ?>

    <form id="rpos-suggest-settings" class="tw-card rpos-suggest-settings" action="<?php echo rpos_e(rpos_url('orders/low_stock')); ?>" method="get" autocomplete="off"
          hx-get="<?php echo rpos_url('orders/low_stock_rows'); ?>" hx-trigger="change, submit" hx-target="#rpos-suggest-rows" hx-swap="innerHTML" hx-sync="this:replace" hx-indicator="#rpos-suggest-rows">
        <?php if ($show_locations) : ?>
            <label class="rpos-suggest-field"><span><?php echo rpos_t('rpos_orders_location'); ?></span>
                <?php echo \Radiance\Picker::select('location', (string) $s['location'], $locations, ['id' => 'rpos-suggest-location']); ?></label>
        <?php endif; ?>
        <label class="rpos-suggest-field"><span><?php echo rpos_t('rpos_orders_sales_window'); ?></span>
            <?php echo \Radiance\Picker::select('window', (string) $s['window'], $windows, ['id' => 'rpos-suggest-window']); ?></label>
        <label class="rpos-suggest-field rpos-suggest-days"><span><?php echo rpos_t('rpos_orders_lead_time'); ?></span>
            <span class="rpos-suggest-unit"><input type="number" name="lead" min="0" max="<?php echo Order_rules::MAX_DAYS; ?>" step="1" inputmode="numeric" value="<?php echo (int) $s['lead']; ?>" class="tw-input tw-input-sm" id="rpos-suggest-lead"> <?php echo rpos_t('rpos_orders_days'); ?></span></label>
        <label class="rpos-suggest-field rpos-suggest-days"><span><?php echo rpos_t('rpos_orders_cover'); ?></span>
            <span class="rpos-suggest-unit"><input type="number" name="cover" min="0" max="<?php echo Order_rules::MAX_DAYS; ?>" step="1" inputmode="numeric" value="<?php echo (int) $s['cover']; ?>" class="tw-input tw-input-sm" id="rpos-suggest-cover"> <?php echo rpos_t('rpos_orders_days'); ?></span></label>
        <label class="rpos-suggest-field rpos-suggest-supplier"><span><?php echo rpos_t('rpos_orders_order_from'); ?></span>
            <?php echo \Radiance\Picker::select('supplier', $s['supplier'] > 0 ? (string) $s['supplier'] : '', $supplier_choices, ['id' => 'rpos-suggest-supplier', 'width' => 'auto']); ?></label>
        <p class="rpos-suggest-settings-hint"><?php echo rpos_e(Lang::line('rpos_orders_settings_hint')); ?></p>
    </form>

    <form id="rpos-suggest-create" hx-post="<?php echo rpos_url('orders/create'); ?>" hx-include="#rpos-suggest-settings" hx-swap="none" hx-disabled-elt="#rpos-suggest-submit" autocomplete="off">
        <div id="rpos-suggest-rows" class="rpos-suggest-rows">
            <?php require __DIR__ . '/low_stock_rows.php'; ?>
        </div>
    </form>
</div>

<?php echo $dialog_html; ?>
