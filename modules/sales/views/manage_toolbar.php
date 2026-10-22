<?php
/*
 * Daily Sales' toolbar (RadOSPOS views/sales/manage.php #toolbar): Delete the ticked sales (Restore while the
 * Deleted filter is on), the date range (today at first), the "[Select]" filters. Drawn inside the list's form, so
 * each of them goes with every request.
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <?php echo $bulk_html; ?>
        <?php echo Table_list::date_range($filters['start_date'], $filters['end_date'], $ranges, $date_format); ?>
        <?php echo Table_list::multiselect('filters', 'filters', $filter_labels, array_keys(array_filter($filters['flags'])), \Radiance\Lang::line('common_none_selected_text')); ?>
    </div>
</div>
