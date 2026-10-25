<?php
/*
 * Daily Sales' toolbar (RadOSPOS views/sales/manage.php #toolbar): Delete the ticked sales (Restore while the
 * Deleted filter is on), the date range (today at first), the "[Select]" filters. Drawn inside the list's form, so
 * each of them goes with every request. A person who sees only their own sales (#96) has the employee fixed to them,
 * said at the end ($own_name: their name, null for who sees the shop's); nothing in the request can change it.
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <?php echo $bulk_html; ?>
        <?php echo Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format); ?>
        <?php echo Table_list::multiselect('filters', 'filters', $filter_labels, array_keys(array_filter($filters['flags'])), \Radiance\Lang::line('common_none_selected_text')); ?>
        <?php if (($own_name ?? null) !== null) : ?>
        <span class="rpos-own-sales" title="<?php echo rpos_t('rpos_sales_own_only_help'); ?>"><span class="glyphicon glyphicon-user" aria-hidden="true"></span><?php echo rpos_e(\Radiance\Lang::line('rpos_sales_own_only', $own_name)); ?></span>
        <?php endif; ?>
    </div>
</div>
