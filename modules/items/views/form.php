<?php
/*
 * The item form, drawn as it looks once rpos-float.js has run: floating
 * labels inside the fields (.rf, .rf-host / .rf-group, .rf-label), captions above radios and checkboxes
 * (.rf-caption), so the Radiance CSS draws it the same. Posted with HTMX into the dialog; a problem comes back as
 * this form again, with the messages in #error_message_box and the fields marked .has-error.
 */
$L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$v = static fn (string $field): string => rpos_e((string) ($values[$field] ?? ''));
$has_error = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$action = rpos_url('items/save' . ($item_id !== null ? '/' . $item_id : ''));

/* a text field with its label inside; $addon: HTML of an addon before the field (an icon), $after an addon after it */
$text = static function (string $name, string $label, string $value, array $o = []) use ($has_error): string {
    $required = !empty($o['required']) ? 'required ' : '';
    $col = $o['col'] ?? 'tw-col-8';
    $class = $o['class'] ?? 'tw-input tw-input-sm';
    $attrs = $o['attrs'] ?? '';
    $id = $o['id'] ?? $name;
    $input = '<input type="text" name="' . rpos_e($name) . '" value="' . $value . '" id="' . rpos_e($id) . '" class="' . $class . '"' . $attrs . ' placeholder=" ">';
    $error = $has_error($o['error'] ?? $name);
    if (isset($o['addon']) || isset($o['after'])) {
        $group = 'input-group tw-input-group' . (!empty($o['group_sm']) ? ' tw-input-group-sm' : '') . ' rf-group';
        $before = isset($o['addon']) ? '<span class="tw-input-group-addon tw-input-group-addon-sm">' . $o['addon'] . '</span>' : '';
        $after = isset($o['after']) ? '<span class="tw-input-group-addon tw-input-group-addon-sm">' . $o['after'] . '</span>' : '';

        return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf' . $error . '"><div class="' . $col . '"><div class="' . $group . '">'
            . $before . $input . $after
            . '<label for="' . rpos_e($id) . '" class="' . $required . 'tw-form-label tw-col-3 rf-label" style="--rf-left: ' . ($o['left'] ?? '32px') . ';">' . rpos_e($label) . '</label>'
            . '</div></div></div>';
    }

    return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf' . $error . '"><div class="' . $col . ' rf-host">' . $input
        . '<label for="' . rpos_e($id) . '" class="' . $required . 'tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;">' . rpos_e($label) . '</label></div></div>';
};
/* a select with its label inside (.rf-picker) */
$select = static function (string $name, string $label, array $options, string $selected, string $id = '') use ($has_error): string {
    $id = $id !== '' ? $id : $name;
    $html = '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker' . $has_error($name) . '"><div class="tw-col-8 rf-host">'
        . '<select name="' . rpos_e($name) . '" id="' . rpos_e($id) . '" class="tw-input">';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . rpos_e((string) $text) . '</option>';
    }

    return $html . '</select><label for="' . rpos_e($id) . '" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;">' . rpos_e($label) . '</label></div></div>';
};
/* a checkbox under its caption */
$check = static function (string $name, string $label, bool $on): string {
    return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption"><label for="' . rpos_e($name) . '" class="tw-form-label tw-col-3 rf-caption-label">' . rpos_e($label) . '</label>'
        . '<div class="tw-col-1"><input type="checkbox" name="' . rpos_e($name) . '" value="1" id="' . rpos_e($name) . '"' . ($on ? ' checked' : '') . '></div></div>';
};
$money_addon = '<b>' . rpos_e($currency_symbol) . '</b>';
$money_opts = static fn (array $o) => ($currency_after ? ['after' => $money_addon, 'left' => '0px'] : ['addon' => $money_addon, 'left' => '23px']) + ['col' => 'tw-col-4', 'group_sm' => true] + $o;
?>
<div id="item_form_wrap" data-rpos-dialog-default="<?= $item_id === null ? 'new' : 'submit' ?>">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : '' ?>>
    <?php foreach (array_unique($errors) as $field => $message) : ?>
    <li><label class="has-error"<?= $field !== '_' ? ' for="' . rpos_e((string) $field) . '"' : '' ?>><?= rpos_e(str_starts_with($message, 'items_') || str_starts_with($message, 'attributes_') || str_starts_with($message, 'rpos_') ? $L($message) : $message) ?></label></li>
    <?php endforeach; ?>
</ul>
<?= $vat_exempt_html ?? '' /* #101: "VAT-exempt by law?" (views/vat_exempt_notice.php) */ ?>

<form action="<?= rpos_e($action) ?>" id="item_form" enctype="multipart/form-data" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e($action) ?>" hx-encoding="multipart/form-data" hx-target="#item_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="item_basic_info">
        <?= $text('item_number', $L('items_item_number'), $v('item_number'), ['addon' => '<span class="glyphicon glyphicon-barcode"></span>', 'attrs' => ' autocomplete="off"']) ?>

        <?= $text('name', $L('items_name'), $v('name'), ['required' => true]) ?>

        <?= $text('category', $L('items_category'), $v('category'), ['required' => true, 'addon' => '<span class="glyphicon glyphicon-tag"></span>', 'attrs' => ' list="item_categories" autocomplete="off"']) ?>
        <datalist id="item_categories">
            <?php foreach ($categories as $category) : ?>
            <option value="<?= rpos_e($category) ?>"></option>
            <?php endforeach; ?>
        </datalist>

        <div id="attributes"><?= $attributes_html ?></div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
            <label for="stock_type_0" class="tw-form-label tw-col-3 rf-caption-label"><?= rpos_t('items_stock_type') ?></label>
            <div class="tw-col-8">
                <label class="tw-radio-inline"><input type="radio" name="stock_type" value="0" id="stock_type_0"<?= $values['stock_type'] !== '1' ? ' checked' : '' ?>> <?= rpos_t('items_stock') ?></label>
                <label class="tw-radio-inline"><input type="radio" name="stock_type" value="1" id="stock_type_1"<?= $values['stock_type'] === '1' ? ' checked' : '' ?>> <?= rpos_t('items_nonstock') ?></label>
            </div>
        </div>

        <?php // an item is just an item (owner, 2026-11-08: "pag item item lang sya", "TANGGALIN MO NA"): no "Kit" kind; a kit
              // picks its items in Item kits. The row shows only where the shop has another kind (amount entry, temporary) ?>
        <?php if ($derive_sale_quantity || $allow_temp) : ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
            <label for="item_type_0" class="tw-form-label tw-col-3 rf-caption-label"><?= rpos_t('items_type') ?></label>
            <div class="tw-col-8">
                <label class="tw-radio-inline"><input type="radio" name="item_type" value="0" id="item_type_0"<?= $values['item_type'] !== '2' && $values['item_type'] !== '3' ? ' checked' : '' ?>> <?= rpos_t('items_standard') ?></label>
                <?php if ($derive_sale_quantity) : ?>
                <label class="tw-radio-inline"><input type="radio" name="item_type" value="2" id="item_type_2"<?= $values['item_type'] === '2' ? ' checked' : '' ?>> <?= rpos_t('items_amount_entry') ?></label>
                <?php endif; ?>
                <?php if ($allow_temp) : ?>
                <label class="tw-radio-inline"><input type="radio" name="item_type" value="3" id="item_type_3"<?= $values['item_type'] === '3' ? ' checked' : '' ?>> <?= rpos_t('items_temp') ?></label>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?= $select('supplier_id', $L('items_supplier'), ['' => $L('items_none')] + $suppliers, $values['supplier_id'], 'supplier') ?>

        <?= $text('cost_price', $L('items_cost_price'), $v('cost_price'), $money_opts(['required' => true, 'attrs' => ' inputmode="decimal" onclick="this.select();"'])) ?>

        <?= $text('unit_price', $L('items_unit_price'), $v('unit_price'), $money_opts(['required' => true, 'attrs' => ' inputmode="decimal" onclick="this.select();"'])) ?>

        <?php if ($destination_tax) : ?>
        <?php // a type-ahead text field (the shop's tax categories) over the hidden id that is saved; a name typed that is not on the list, or an emptied field, leaves the id as it was (ts/rpos-dialog.ts) ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf<?= $has_error('tax_category_id') ?>">
            <div class="tw-col-8">
                <div class="input-group tw-input-group tw-input-group-sm rf-group">
                    <input type="text" name="tax_category" value="<?= rpos_e((string) ($tax_categories[(int) $values['tax_category_id']] ?? '')) ?>" id="tax_category" class="tw-input tw-input-sm" size="50" autocomplete="off" placeholder=" " list="item_tax_categories" data-rpos-datalist-id="tax_category_id"><label for="tax_category" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 0px;"><?= rpos_t('taxes_tax_category') ?></label>
                    <input type="hidden" name="tax_category_id" value="<?= $v('tax_category_id') ?>">
                </div>
                <datalist id="item_tax_categories">
                    <?php $rpos_by_name = $tax_categories; uasort($rpos_by_name, 'strcasecmp'); // Tax_category::get_tax_category_suggestions: ORDER BY tax_category ?>
                    <?php foreach ($rpos_by_name as $tax_category_id => $tax_category) : ?>
                    <option value="<?= rpos_e((string) $tax_category) ?>" data-id="<?= (int) $tax_category_id ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
        </div>
        <?php else : ?>
            <?php foreach ([0, 1] as $i) : ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption<?= $has_error('tax_percent_' . $i) ?>">
            <label for="tax_name_<?= $i + 1 ?>" class="tw-form-label tw-col-3 rf-caption-label"><?= rpos_t('items_tax_' . ($i + 1)) ?></label>
            <div class="tw-col-4">
                <input type="text" name="tax_names[]" value="<?= rpos_e($taxes[$i]['name']) ?>" id="tax_name_<?= $i + 1 ?>" class="tw-input tw-input-sm">
            </div>
            <div class="tw-col-4">
                <div class="input-group tw-input-group tw-input-group-sm">
                    <input type="text" name="tax_percents[]" value="<?= rpos_e($taxes[$i]['percent']) ?>" id="tax_percent_name_<?= $i + 1 ?>" class="tw-input tw-input-sm" inputmode="decimal" aria-label="<?= rpos_t('items_tax_percents') ?>">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><b>%</b></span>
                </div>
            </div>
        </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <?= $coverage_html ?? '' /* which special discounts cover it (#99, views/coverage.php) */ ?>

        <?php if ($include_hsn) : ?>
        <?= $text('hsn_code', $L('items_hsn_code'), $v('hsn_code')) ?>
        <?php endif; ?>

        <?php // the stock is shown, not changed here: Receiving, or Update Inventory (owner, 2026-10-24) ?>
        <?php foreach ($locations as $location_id => $location_name) : ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-4 rf-host">
                <input type="text" value="<?= $v('quantity_' . $location_id) ?>" id="quantity_<?= (int) $location_id ?>" class="tw-input tw-input-sm" disabled placeholder=" ">
                <label for="quantity_<?= (int) $location_id ?>" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_e($L('items_quantity_at_location', $location_name)) ?></label>
            </div>
        </div>
        <?php endforeach; ?>
        <p class="rpos-items-stock-note"><?= rpos_e(\Radiance\Lang::line('rpos_items_stock_note', $L('items_count'))) ?></p>

        <?= $text('receiving_quantity', $L('items_receiving_quantity'), $v('receiving_quantity'), ['required' => true, 'col' => 'tw-col-4', 'class' => 'required tw-input tw-input-sm', 'attrs' => ' inputmode="decimal" onclick="this.select();"']) ?>

        <?= $text('reorder_level', $L('items_reorder_level'), $v('reorder_level'), ['required' => true, 'col' => 'tw-col-4', 'attrs' => ' inputmode="decimal" onclick="this.select();"']) ?>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf<?= $has_error('description') ?>">
            <div class="tw-col-8 rf-host">
                <textarea name="description" cols="40" rows="10" id="description" class="tw-input tw-input-sm" placeholder=" "><?= $v('description') ?></textarea>
                <label for="description" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_description') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption<?= $has_error('item_image') ?>">
            <label for="items_image" class="tw-form-label tw-col-3 rf-caption-label"><?= rpos_t('items_image') ?></label>
            <div class="tw-col-8">
                <div class="fileinput <?= $picture_url !== '' ? 'fileinput-exists' : 'fileinput-new' ?>" data-provides="fileinput">
                    <div class="fileinput-new thumbnail" style="width: 100px; height: 100px;"></div>
                    <div class="fileinput-preview fileinput-exists thumbnail" style="max-width: 100px; max-height: 100px;">
                        <?php // the stored picture's size holds its room while it loads (a rounded placeholder there, rpos-motion.css) ?>
                        <?php $picture_size = $picture_size ?? null; ?>
                        <img alt="<?= rpos_t('items_image') ?>" src="<?= rpos_e($picture_url) ?>" style="max-height: 100%; max-width: 100%;<?= $picture_size !== null ? ' height: auto;' : '' ?>"<?= $picture_size !== null ? ' width="' . $picture_size[0] . '" height="' . $picture_size[1] . '"' : '' ?><?= $picture_url !== '' ? ' data-rpos-skeleton="box"' : '' ?> data-rpos-preview>
                    </div>
                    <div>
                        <span class="tw-btn tw-btn-sm btn-file">
                            <span class="fileinput-new"><?= rpos_icon('image') ?><?= rpos_t('items_select_image') ?></span>
                            <span class="fileinput-exists"><?= rpos_icon('image') ?><?= rpos_t('items_change_image') ?></span>
                            <input type="file" name="item_image" id="items_image" accept="image/*">
                        </span>
                        <a href="#" class="tw-btn tw-btn-sm fileinput-exists" data-dismiss="fileinput"><?= rpos_icon('image-off') ?><?= rpos_t('items_remove_image') ?></a>
                        <input type="hidden" name="remove_image" value="1" disabled data-rpos-remove-image>
                    </div>
                </div>
            </div>
        </div>

        <?= $check('is_serialized', $L('items_is_serialized'), (bool) $values['is_serialized']) ?>

        <?php if ($multi_pack) : ?>
        <?= $text('qty_per_pack', $L('items_qty_per_pack'), $v('qty_per_pack'), ['col' => 'tw-col-4', 'attrs' => ' inputmode="decimal"']) ?>
        <?= $text('pack_name', $L('items_pack_name'), $v('pack_name'), ['attrs' => ' maxlength="8"']) ?>
        <?php /* the low sell item is kept as it is (choosing another one is not ported yet) */ ?>
        <input type="hidden" name="low_sell_item_id" value="<?= $v('low_sell_item_id') ?>">
        <?php endif; ?>

        <?php // no Deleted box (owner, 2026-11-08): the list's Delete moves an item to Archived, Restore brings it back ?>
    </fieldset>
</form>
<?= $scan_photos_html ?? '' /* #338: "Photos for the scan" (views/scan_photos.php), outside the form: each slot posts on its own */ ?>
</div>
