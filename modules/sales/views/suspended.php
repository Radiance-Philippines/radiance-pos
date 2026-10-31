<?php
/*
 * The suspended sales (RadOSPOS views/sales/suspended.php), in the slide-over with its Close button: the document,
 * date, (table,) customer, employee and comment of each, with Unsuspend, which puts the sale back on the register.
 * The same markup: the table always shows its headers, an empty one says "No records to display." (RadOSPOS
 * radiance_no_records), and the dialog is 750 px wide from 768 px up (RadOSPOS's own <style> here).
 */
?>
<style>
@media (min-width: 768px)
{
    .modal-dlg .modal-dialog
    {
        width: 750px !important;
    }
}
</style>
<table id="suspended_sales_table" class="tw-data-table tw-data-table-striped tw-data-table-hover">
    <thead>
        <tr bgcolor="#CCC">
            <th><?php echo rpos_t('sales_suspended_doc_id'); ?></th>
            <th><?php echo rpos_t('sales_date'); ?></th>
            <?php if ($dinner_tables) : ?>
            <th><?php echo rpos_t('sales_table'); ?></th>
            <?php endif; ?>
            <th><?php echo rpos_t('sales_customer'); ?></th>
            <th><?php echo rpos_t('sales_employee'); ?></th>
            <th><?php echo rpos_t('sales_comments'); ?></th>
            <th><?php echo rpos_t('sales_unsuspend_and_delete'); ?></th>
        </tr>
    </thead>
    <tbody>
        <?php if ($suspended_sales === []) : ?>
        <tr class="radiance-empty-row"><td colspan="<?php echo $dinner_tables ? 7 : 6; ?>"><?php echo rpos_t('radiance_no_records'); ?></td></tr>
        <?php endif; ?>
        <?php foreach ($suspended_sales as $sale) : ?>
        <tr>
            <td><?php echo rpos_e($sale['doc_id']); ?></td>
            <td><?php echo rpos_e(date($dateformat, strtotime((string) $sale['sale_time']) ?: time())); ?></td>
            <?php if ($dinner_tables) : ?>
            <td><?php echo rpos_e((string) ($sale['dinner_table'] ?? '')); ?></td>
            <?php endif; ?>
            <td><?php echo $sale['customer_id'] !== null ? rpos_e(trim($sale['c_first'] . ' ' . $sale['c_last'])) : '&nbsp;'; ?></td>
            <td><?php echo $sale['employee_id'] !== null ? rpos_e(trim($sale['e_first'] . ' ' . $sale['e_last'])) : '&nbsp;'; ?></td>
            <td><?php echo rpos_e((string) $sale['comment']); ?></td>
            <td>
                <button type="button" class="tw-btn tw-btn-primary tw-btn-xs tw-float-right" data-dialog-close-after
                        hx-post="<?php echo rpos_url('sales/unsuspend'); ?>" hx-vals='<?php echo rpos_e(json_encode(['suspended_sale_id' => (string) $sale['sale_id']])); ?>'
                        hx-target="#rpos-register" hx-swap="innerHTML"><?php echo rpos_icon('play'); ?><?php echo rpos_t('sales_unsuspend'); ?></button>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
