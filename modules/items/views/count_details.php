<?php
/*
 * "Inventory Count Details", the item's stock card (RadOSPOS views/items/form_count_details.php): the item, a stock
 * location and its quantity now, and every stock move there, newest first (date, employee, in/out, remarks).
 */
?>
<div id="count_details_wrap" data-rpos-dialog-default="close">
<form id="item_form" onsubmit="return false">
    <fieldset id="count_item_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8">
                <div class="input-group tw-input-group rf-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-barcode"></span></span>
                    <input type="text" name="item_number" value="<?= rpos_e((string) $item['item_number']) ?>" id="item_number" class="tw-input tw-input-sm" disabled placeholder=" ">
                    <label for="item_number" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 32px;"><?= rpos_t('items_item_number') ?></label>
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <input type="text" name="name" value="<?= rpos_e((string) $item['name']) ?>" id="name" class="tw-input tw-input-sm" disabled placeholder=" ">
                <label for="name" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_name') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8">
                <div class="input-group tw-input-group rf-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-tag"></span></span>
                    <input type="text" name="category" value="<?= rpos_e((string) $item['category']) ?>" id="category" class="tw-input tw-input-sm" disabled placeholder=" ">
                    <label for="category" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 32px;"><?= rpos_t('items_category') ?></label>
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker">
            <div class="tw-col-8 rf-host">
                <select name="stock_location" id="stock_location" class="tw-input"
                    hx-get="<?= rpos_e(rpos_url('items/count_details/' . (int) $item['item_id'])) ?>" hx-trigger="change" hx-target="#rpos-dialog-message" hx-swap="innerHTML" hx-indicator="#rpos-dialog">
                    <?php foreach ($locations as $id => $name) : ?>
                    <option value="<?= (int) $id ?>"<?= (int) $id === $location_id ? ' selected' : '' ?>><?= rpos_e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="stock_location" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_stock_location') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-4 rf-host">
                <input type="text" name="quantity" value="<?= rpos_e($quantity_text[$location_id] ?? '0') ?>" id="quantity" class="tw-input tw-input-sm" disabled placeholder=" ">
                <label for="quantity" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_current_quantity') ?></label>
            </div>
        </div>
    </fieldset>
</form>

<table id="items_count_details" class="tw-data-table tw-data-table-striped tw-data-table-hover">
    <thead>
        <tr class="tw-data-table-title">
            <th colspan="4"><?= rpos_t('items_inventory_data_tracking') ?></th>
        </tr>
        <tr>
            <th width="30%"><?= rpos_t('items_inventory_date') ?></th>
            <th width="20%"><?= rpos_t('items_inventory_employee') ?></th>
            <th width="20%"><?= rpos_t('items_inventory_in_out_quantity') ?></th>
            <th width="30%"><?= rpos_t('items_inventory_remarks') ?></th>
        </tr>
    </thead>
    <tbody id="inventory_result">
        <?php if ($rows === []) : /* an empty table says so (owner, 2026-10-23) */ ?>
        <tr class="radiance-empty-row"><td colspan="4"><?= rpos_t('radiance_no_records') ?></td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $row) : ?>
        <tr>
            <td><?= rpos_e((string) $row['trans_date']) ?></td>
            <td><?= rpos_e(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))) ?></td>
            <td style="text-align:center"><?= rpos_e(\Radiance\Money::format_quantity((int) $row['trans_inventory'])) ?></td>
            <td><?= rpos_e((string) $row['trans_comment']) ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>
