<?php
/* The register's keyboard shortcuts (RadOSPOS views/sales/help.php): the system keys, then the browser's. */
$system = [['ESC', 'sales_key_cancel'], ['ALT + 1', 'sales_key_item_search'], ['ALT + 2', 'sales_key_customer_search'], ['ALT + 3', 'sales_key_suspend'],
    ['ALT + 4', 'sales_key_suspended'], ['ALT + 5', 'sales_key_tendered'], ['ALT + 6', 'sales_key_payment'], ['ALT + 7', 'sales_key_finish_sale'],
    ['ALT + 8', 'sales_key_finish_quote'], ['ALT + 9', 'sales_key_help_modal']];
$browser = [['F11', 'sales_key_full'], ['CTRL +', 'sales_key_in'], ['CTRL -', 'sales_key_out'], ['CTRL + 0', 'sales_key_restore'], ['CTRL + P', 'sales_key_print'], ['CTRL + F', 'sales_key_search']];
?>
<div class="rpos-help">
    <?php foreach (['sales_key_system' => $system, 'sales_key_browser' => $browser] as $title => $keys) : ?>
        <h3 class="rpos-help-title"><?php echo rpos_t($title); ?></h3>
        <table class="tw-data-table tw-data-table-striped tw-data-table-hover">
            <thead>
                <tr>
                    <th><?php echo rpos_t('sales_key_help'); ?></th>
                    <th><?php echo rpos_t('sales_key_function'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($keys as [$key, $line]) : ?>
                    <tr>
                        <td><code><?php echo rpos_e($key); ?></code></td>
                        <td><?php echo rpos_t($line); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
</div>
