<?php
/*
 * The item's attributes (RadOSPOS views/attributes/item.php): "Add Attribute" lists the definitions not on the item
 * yet; choosing one asks the server for this block again with it added (the values typed so far go along). Each
 * field has a remove button. Text and decimal values may not contain _ or | (OSPOS joins values with them).
 */
?>
<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker">
    <div class="tw-col-8 rf-host">
        <select name="definition_name" id="definition_name" class="tw-input" data-rpos-local="1"
            hx-post="<?= rpos_e(rpos_url('items/attributes' . ($item_id !== null ? '/' . $item_id : ''))) ?>" hx-trigger="change" hx-target="#attributes" hx-swap="innerHTML"
            hx-include="#attributes [name^='attribute_links']" hx-indicator="#rpos-dialog">
            <option value="-1" selected><?= rpos_t('common_none_selected_text') ?></option>
            <?php foreach ($names as $definition_id => $definition_name) : ?>
            <option value="<?= (int) $definition_id ?>"><?= rpos_e($definition_name) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="definition_name" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('attributes_definition_name') ?></label>
    </div>
</div>

<?php foreach ($fields as $definition_id => $field) : ?>
<?php
$name = 'attribute_links[' . (int) $definition_id . ']';
$id = 'attribute_' . (int) $definition_id;
$value = (string) ($field['value']['value'] ?? '');
$label = (string) $field['definition_name'] . (($field['definition_unit'] ?? '') !== '' && $field['definition_unit'] !== null ? ' (' . $field['definition_unit'] . ')' : '');
$error = isset($errors[$id]) ? ' has-error' : '';
$remove = '<span class="tw-input-group-addon tw-input-group-addon-sm tw-btn remove_attribute_btn" role="button" tabindex="0" data-rpos-remove-group aria-label="' . rpos_t('common_remove') . '"><span class="glyphicon glyphicon-trash"></span></span>';
?>
<?php if ($field['definition_type'] === 'CHECKBOX') : ?>
<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
    <label for="<?= $id ?>" class="tw-form-label tw-col-3 rf-caption-label"><?= rpos_e($label) ?></label>
    <div class="tw-col-8"><div class="input-group tw-input-group">
        <input type="hidden" name="<?= rpos_e($name) ?>" value="0">
        <input type="checkbox" name="<?= rpos_e($name) ?>" id="<?= $id ?>" value="1" class="tw-checkbox-inline"<?= $value === '1' ? ' checked' : '' ?>>
        <?= $remove ?>
    </div></div>
</div>
<?php elseif ($field['definition_type'] === 'DROPDOWN') : ?>
<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker">
    <div class="tw-col-8"><div class="input-group tw-input-group rf-group">
        <select name="<?= rpos_e($name) ?>" id="<?= $id ?>" class="tw-input" data-rpos-local="1">
            <?php foreach ($field['options'] as $attribute_id => $option) : ?>
            <option value="<?= (int) $attribute_id ?>"<?= (string) $attribute_id === $value ? ' selected' : '' ?>><?= rpos_e($option) ?></option>
            <?php endforeach; ?>
        </select>
        <?= $remove ?>
        <label for="<?= $id ?>" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 0px;"><?= rpos_e($label) ?></label>
    </div></div>
</div>
<?php else : ?>
<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf<?= $error ?>">
    <div class="tw-col-8"><div class="input-group tw-input-group rf-group">
        <input type="<?= $field['definition_type'] === 'DATE' ? 'date' : 'text' ?>" name="<?= rpos_e($name) ?>" id="<?= $id ?>" value="<?= rpos_e($value) ?>" class="tw-input tw-input-sm<?= $field['definition_type'] !== 'DATE' ? ' valid_chars' : '' ?>" placeholder=" "<?= $field['definition_type'] === 'DECIMAL' ? ' inputmode="decimal"' : '' ?>>
        <?= $remove ?>
        <label for="<?= $id ?>" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 0px;"><?= rpos_e($label) ?></label>
    </div></div>
</div>
<?php endif; ?>
<?php endforeach; ?>
