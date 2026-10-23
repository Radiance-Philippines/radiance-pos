<?php
/*
 * The register's keyboard shortcuts (RadOSPOS views/sales/help.php), in the slide-over with its Close button: two
 * tabs, System Shortcuts and Helpful Shortcuts (the browser's), the same markup; public/js/rpos-people.js switches
 * the tabs (Bootstrap's data-toggle="tab").
 */
$system = [['ESC', 'sales_key_cancel'], ['ALT + 1', 'sales_key_item_search'], ['ALT + 2', 'sales_key_customer_search'], ['ALT + 3', 'sales_key_suspend'],
    ['ALT + 4', 'sales_key_suspended'], ['ALT + 5', 'sales_key_tendered'], ['ALT + 6', 'sales_key_payment'], ['ALT + 7', 'sales_key_finish_sale'],
    ['ALT + 8', 'sales_key_finish_quote'], ['ALT + 9', 'sales_key_help_modal']];
$browser = [['F11', 'sales_key_full'], ['CTRL + ', 'sales_key_in'], ['CTRL -', 'sales_key_out'], ['CTRL + 0', 'sales_key_restore'], ['CTRL + P', 'sales_key_print'], ['CTRL + F', 'sales_key_search']];
?>
<div class="tw-container-fluid">
    <ul class="tw-tabs" id="SCTabs" data-toggle="tab">
        <li class="active"><a href="#system_shortcuts" data-toggle="tab" title="<?php echo rpos_t('sales_key_system'); ?>"><?php echo rpos_t('sales_key_system'); ?></a></li>
        <li><a href="#browser_shortcuts" data-toggle="tab" title="<?php echo rpos_t('sales_key_browser'); ?>"><?php echo rpos_t('sales_key_browser'); ?></a></li>
    </ul>
    <div class="tab-content">
        <?php foreach (['system_shortcuts' => $system, 'browser_shortcuts' => $browser] as $pane => $keys) : ?>
        <div class="tab-pane<?php echo $pane === 'system_shortcuts' ? ' active' : ''; ?>" id="<?php echo $pane; ?>">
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
        </div>
        <?php endforeach; ?>
    </div>
</div>
