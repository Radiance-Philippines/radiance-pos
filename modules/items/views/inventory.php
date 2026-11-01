<?php
/*
 * "Update Inventory": the item, a stock location of the person's, its
 * quantity now, the amount to add (or, negative, subtract), its reason (required, #199: modules/items/Stock_reasons.php)
 * and remarks (needed for Other). Saving writes a row to {inventory} ("<reason>: <remarks>") and moves
 * {item_quantities} by the amount.
 */
$selected = (int) (is_scalar($posted['stock_location'] ?? null) ? $posted['stock_location'] : $location_id);
$reason = is_string($posted['reason'] ?? null) ? $posted['reason'] : '';
$quantities_json = json_encode(array_map('strval', $quantity_text), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$action = rpos_url('items/save_inventory/' . (int) $item['item_id']);
?>
<div id="inventory_form_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : '' ?>>
    <?php foreach (array_unique($errors) as $field => $message) : ?>
    <li><label class="has-error" for="<?= rpos_e((string) $field) ?>"><?= rpos_t($message) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($action) ?>" id="item_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e($action) ?>" hx-target="#inventory_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <fieldset id="inv_item_basic_info">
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

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker<?= isset($errors['stock_location']) ? ' has-error' : '' ?>">
            <div class="tw-col-8 rf-host">
                <select name="stock_location" id="stock_location" class="tw-input" data-rpos-quantities="<?= rpos_e((string) $quantities_json) ?>" data-rpos-quantity-target="#quantity">
                    <?php foreach ($locations as $id => $name) : ?>
                    <option value="<?= (int) $id ?>"<?= (int) $id === $selected ? ' selected' : '' ?>><?= rpos_e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="stock_location" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_stock_location') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-4 rf-host">
                <input type="text" name="quantity" value="<?= rpos_e($quantity_text[$selected] ?? '0') ?>" id="quantity" class="tw-input tw-input-sm" disabled placeholder=" ">
                <label for="quantity" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_current_quantity') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf<?= isset($errors['newquantity']) ? ' has-error' : '' ?>">
            <?php // − and + beside it (owner, 2026-10-24: "update stock modal must have + and - buttons as well"; public/js/rpos.js) ?>
            <div class="tw-col-4 rpos-stepper rpos-stepper-field">
                <button type="button" class="rpos-stepper-btn" data-rpos-step="-1" data-rpos-step-for="#newquantity" aria-label="<?= rpos_t('rpos_items_qty_less') ?>">&minus;</button>
                <div class="rf-host">
                    <input type="text" name="newquantity" value="<?= rpos_e(is_string($posted['newquantity'] ?? null) ? $posted['newquantity'] : '') ?>" id="newquantity" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" placeholder=" " data-rpos-stepper="delta" data-rpos-new-total="#rpos-new-total">
                    <label for="newquantity" class="required tw-form-label tw-col-3 rf-label" style="--rf-left: 0px;"><?= rpos_t('items_add_minus') ?></label>
                </div>
                <button type="button" class="rpos-stepper-btn" data-rpos-step="1" data-rpos-step-for="#newquantity" aria-label="<?= rpos_t('rpos_items_qty_more') ?>">+</button>
            </div>
            <p class="rpos-new-total" id="rpos-new-total" data-label="<?= rpos_t('rpos_items_new_total') ?>" aria-live="polite"></p>
        </div>

        <?php // why (#199, Stock_reasons): required; grouped by the way it moves the stock ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker<?= isset($errors['reason']) ? ' has-error' : '' ?>">
            <div class="tw-col-8 rf-host">
                <select name="reason" id="reason" class="tw-input" required aria-describedby="rpos-reason-help">
                    <option value=""<?= $reason === '' ? ' selected' : '' ?>><?= rpos_t('rpos_items_reason_pick') ?></option>
                    <?php foreach (Stock_reasons::groups() as $way => $codes) : ?>
                    <optgroup label="<?= rpos_t(['out' => 'rpos_items_reason_out', 'in' => 'rpos_items_reason_in', '' => 'rpos_items_reason_either'][$way]) ?>">
                        <?php foreach ($codes as $code) : ?>
                        <option value="<?= rpos_e($code) ?>"<?= $code === $reason ? ' selected' : '' ?>><?= rpos_t('rpos_items_reason_' . $code) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?>
                </select>
                <label for="reason" class="required tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('rpos_items_reason') ?></label>
                <p id="rpos-reason-help" class="tw-text-sm tw-text-slate-600 tw-mt-1 tw-mb-0"><?= rpos_t('rpos_items_reason_help') ?></p>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf<?= isset($errors['trans_comment']) ? ' has-error' : '' ?>">
            <div class="tw-col-8 rf-host">
                <textarea name="trans_comment" cols="40" rows="10" id="trans_comment" class="tw-input tw-input-sm" placeholder=" " maxlength="<?= Stock_reasons::NOTE_MAX ?>"><?= rpos_e(is_string($posted['trans_comment'] ?? null) ? $posted['trans_comment'] : '') ?></textarea>
                <label for="trans_comment" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_inventory_comments') ?></label>
            </div>
        </div>
    </fieldset>
</form>
</div>
