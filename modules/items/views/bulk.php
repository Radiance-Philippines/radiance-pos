<?php
/*
 * Bulk edit (RadOSPOS views/items/form_bulk.php): every field starts blank and only what is typed or chosen changes,
 * on every ticked item. Taxes: Tax 1 and Tax 2 on every shop, as RadOSPOS; typing Tax 1 replaces all their taxes, after
 * a confirm (the base tax system only: on a destination-tax shop the save leaves items_taxes alone).
 */
$L = static fn (string $key): string => \Radiance\Lang::line($key);
// RadOSPOS disables Tax 2 when the form opens and opens it once Tax 1 has something; a form sent back keeps it open
$tax_2_closed = $errors === [] || trim($taxes[0]['name'] . $taxes[0]['percent']) === '';
$err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$money_addon = '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>';
$text_field = static function (string $name, string $label, string $value, string $col, string $addon_html = '', string $left = '15px', string $attrs = '') use ($err): string {
    $input = '<input type="text" name="' . rpos_e($name) . '" value="' . rpos_e($value) . '" id="' . rpos_e($name) . '" class="tw-input tw-input-sm"' . $attrs . ' placeholder=" ">';
    $label_html = '<label for="' . rpos_e($name) . '" class="tw-form-label tw-col-3 rf-label" style="--rf-left: ' . $left . ';">' . rpos_e($label) . '</label>';
    if ($addon_html !== '') {
        return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf' . $err($name) . '"><div class="' . $col . '"><div class="input-group tw-input-group tw-input-group-sm rf-group">' . $addon_html . $input . $label_html . '</div></div></div>';
    }

    return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf' . $err($name) . '"><div class="' . $col . ' rf-host">' . $input . $label_html . '</div></div>';
};
$choice = static function (string $name, string $label, array $options, string $selected): string {
    $html = '<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker"><div class="tw-col-8 rf-host"><select name="' . rpos_e($name) . '" id="' . rpos_e($name) . '" class="tw-input">';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . rpos_e($text) . '</option>';
    }

    return $html . '</select><label for="' . rpos_e($name) . '" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;">' . rpos_e($label) . '</label></div></div>';
};
?>
<div id="bulk_form_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('items_edit_fields_you_want_to_update') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : '' ?>>
    <?php foreach (array_unique($errors) as $field => $message) : ?>
    <li><label class="has-error"<?= $field !== '_' ? ' for="' . rpos_e((string) $field) . '"' : '' ?>><?= rpos_t($message) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e(rpos_url('items/bulk_update')) ?>" id="item_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('items/bulk_update')) ?>" hx-target="#bulk_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form
    data-rpos-confirm="<?= rpos_t('items_confirm_bulk_edit_wipe_taxes') ?>" data-rpos-confirm-when="#tax_name_1, #tax_percent_name_1">
    <?= rpos_csrf_field() ?>
    <?php foreach ($ids as $id) : ?>
    <input type="hidden" name="ids[]" value="<?= (int) $id ?>">
    <?php endforeach; ?>
    <fieldset id="bulk_item_basic_info">
        <?= $text_field('name', $L('items_name'), $values['name'], 'tw-col-8') ?>
        <?= $text_field('category', $L('items_category'), $values['category'], 'tw-col-8', '<span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-tag"></span></span>', '32px', ' list="bulk_categories" autocomplete="off"') ?>
        <datalist id="bulk_categories">
            <?php foreach ($categories as $category) : ?>
            <option value="<?= rpos_e($category) ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <?= $choice('supplier_id', $L('items_supplier'), ['' => $L('items_none')] + $suppliers, $values['supplier_id']) ?>
        <?= $text_field('cost_price', $L('items_cost_price'), $values['cost_price'], 'tw-col-4', $currency_after ? '' : $money_addon, $currency_after ? '15px' : '23px', ' inputmode="decimal"') ?>
        <?= $text_field('unit_price', $L('items_unit_price'), $values['unit_price'], 'tw-col-4', $currency_after ? '' : $money_addon, $currency_after ? '15px' : '23px', ' inputmode="decimal"') ?>
        <?php // RadOSPOS shows Tax 1 and Tax 2 on every shop; Tax 2 opens once Tax 1 has something (on leaving it). A destination-tax shop's save leaves the items' taxes alone (Item_rules::parse_bulk) ?>
        <?php foreach ([0, 1] as $i) : ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption<?= $err('tax_percent_' . $i) ?>">
            <label for="tax_percent_<?= $i + 1 ?>" class="tw-form-label tw-col-3 rf-caption-label"><?= rpos_t('items_tax_' . ($i + 1)) ?></label>
            <div class="tw-col-4">
                <input type="text" name="tax_names[]" value="<?= rpos_e($taxes[$i]['name']) ?>" id="tax_name_<?= $i + 1 ?>" class="tw-input tw-input-sm"<?= $i === 1 && $tax_2_closed ? ' disabled data-rpos-open-after="#tax_name_1, #tax_percent_name_1"' : '' ?>>
            </div>
            <div class="tw-col-4">
                <div class="input-group tw-input-group tw-input-group-sm">
                    <input type="text" name="tax_percents[]" value="<?= rpos_e($taxes[$i]['percent']) ?>" id="tax_percent_name_<?= $i + 1 ?>" class="tw-input tw-input-sm" inputmode="decimal" aria-label="<?= rpos_t('items_tax_percents') ?>"<?= $i === 1 && $tax_2_closed ? ' disabled data-rpos-open-after="#tax_name_1, #tax_percent_name_1"' : '' ?>>
                    <span class="input-group tw-input-group tw-input-group-addon"><b>%</b></span>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?= $coverage_html ?? '' /* which special discounts cover them (#99, views/coverage_bulk.php) */ ?>
        <?= $text_field('reorder_level', $L('items_reorder_level'), $values['reorder_level'], 'tw-col-4', '', '15px', ' inputmode="decimal"') ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <textarea name="description" cols="40" rows="10" id="description" class="tw-input tw-input-sm" placeholder=" "><?= rpos_e($values['description']) ?></textarea>
                <label for="description" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_description') ?></label>
            </div>
        </div>
        <?= $choice('allow_alt_description', $L('items_allow_alt_description'), ['' => $L('items_do_nothing'), '1' => $L('items_change_all_to_allow_alt_desc'), '0' => $L('items_change_all_to_not_allow_allow_desc')], $values['allow_alt_description']) ?>
        <?= $choice('is_serialized', $L('items_is_serialized'), ['' => $L('items_do_nothing'), '1' => $L('items_change_all_to_serialized'), '0' => $L('items_change_all_to_unserialized')], $values['is_serialized']) ?>
    </fieldset>
</form>
</div>
