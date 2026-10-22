<?php
/*
 * The definition form (RadOSPOS views/attributes/form.php): Add Attribute (the name), Attribute Type, Group, Attribute
 * Visibility, Measurement Unit (DECIMAL), Attribute Values (DROPDOWN). The same markup and classes; rpos-float.js
 * floats the labels as radiance-float.js does; public/js/rpos-catalogue.js shows each type's fields and runs the
 * values (+ / trash: saved at once on a saved dropdown, as in OSPOS; kept on the page until Submit on a new one).
 * The type list as OSPOS's script left it: a new definition starts on GROUP (its own option hidden); DATE, DECIMAL and
 * a saved GROUP cannot change (the list is disabled); DROPDOWN and CHECKBOX hide GROUP, DATE and DECIMAL; TEXT hides
 * GROUP. The category dropdown (-1) keeps its name and type, and has no group or visibility.
 * @var int $definition_id
 * @var bool $is_new
 * @var bool $is_category
 * @var string|null $stored_type
 * @var array<string, string> $values
 * @var array<string, array{key: string, args: list<string>}> $errors
 * @var array<string, string> $groups
 */
$rpos_action = rpos_url('attributes/save_definition/' . $definition_id);
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_type = Attribute_rules::TYPES[(int) $values['definition_type']] ?? 'GROUP';
$rpos_allowed = Attribute_rules::allowed_types($stored_type, $is_category);
$rpos_locked = $is_category || ($stored_type !== null && in_array($stored_type, ['DATE', 'DECIMAL', 'GROUP'], true));
// the options a type hides (disable_definition_types): a new definition hides GROUP although it starts on it
$rpos_hidden = $stored_type === null ? ['GROUP'] : array_diff(Attribute_rules::TYPES, $rpos_allowed);
?>
<div id="attribute_form_wrap" class="rpos-attribute-form" data-rpos-dialog-default="submit" data-rpos-attribute-form
    data-definition-id="<?= (int) $definition_id ?>" data-new="<?= $is_new ? '1' : '0' ?>" data-category="<?= $is_category ? '1' : '0' ?>"
    data-add-url="<?= rpos_e(rpos_url('attributes/save_attribute_value')) ?>" data-remove-url="<?= rpos_e(rpos_url('attributes/delete_attribute_value')) ?>"
    data-invalid-chars="<?= rpos_t('attributes_attribute_value_invalid_chars') ?>" data-delete-label="<?= rpos_t('common_delete') ?>">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach (array_unique(array_map(static fn (array $e): string => Attribute_rules::message($e), $errors)) as $rpos_field => $rpos_message) : ?>
    <li><label class="has-error"<?= $rpos_field !== '_' ? ' for="' . rpos_e((string) $rpos_field) . '"' : '' ?>><?= rpos_e($rpos_message) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($rpos_action) ?>" id="attribute_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#attribute_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="attribute_basic_info">

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('definition_name') ?>">
            <label for="definition_name" class="required tw-form-label tw-col-3"><?= rpos_t('attributes_definition_name') ?></label>
            <div class="tw-col-8">
                <input type="text" name="definition_name" value="<?= rpos_e($values['definition_name']) ?>" id="definition_name" class="tw-input tw-input-sm"<?= $is_category ? ' disabled' : '' ?>>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('definition_type') ?>">
            <label for="definition_type" class="required tw-form-label tw-col-3"><?= rpos_t('attributes_definition_type') ?></label>
            <div class="tw-col-8">
                <select name="definition_type" id="definition_type" class="tw-input"<?= $rpos_locked ? ' disabled' : '' ?>>
                    <?php foreach (Attribute_rules::TYPES as $rpos_index => $rpos_name) : ?>
                    <option value="<?= $rpos_index ?>"<?= $rpos_name === $rpos_type ? ' selected="selected"' : '' ?><?= in_array($rpos_name, $rpos_hidden, true) ? ' style="display: none;" hidden' : '' ?>><?= rpos_e($rpos_name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('definition_group') ?><?= $is_category ? ' hidden' : '' ?>">
            <label for="definition_group" class="tw-form-label tw-col-3"><?= rpos_t('attributes_definition_group') ?></label>
            <div class="tw-col-8">
                <select name="definition_group" id="definition_group" class="tw-input">
                    <?php foreach ($groups as $rpos_value => $rpos_text) : ?>
                    <option value="<?= rpos_e((string) $rpos_value) ?>"<?= (string) $rpos_value === $values['definition_group'] ? ' selected="selected"' : '' ?>><?= rpos_e($rpos_text) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $is_category || $rpos_type === 'GROUP' ? ' hidden' : '' ?>" data-rpos-attribute-row="flags">
            <label for="definition_flags" class="tw-form-label tw-col-3"><?= rpos_t('attributes_definition_flags') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <?= Table_list::multiselect('definition_flags', 'definition_flags', $flag_options, $selected_flags, \Radiance\Lang::line('common_none_selected_text')) ?>
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('definition_unit') ?><?= $rpos_type !== 'DECIMAL' ? ' hidden' : '' ?>" data-rpos-attribute-row="unit">
            <label for="definition_unit" class="tw-form-label tw-col-3"><?= rpos_t('attributes_definition_unit') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <input type="text" name="definition_unit" value="<?= rpos_e($values['definition_unit']) ?>" class="tw-input tw-input-sm" id="definition_unit">
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('definition_value') ?><?= $rpos_type !== 'DROPDOWN' ? ' hidden' : '' ?>" data-rpos-attribute-row="values">
            <label for="definition_value" class="tw-form-label tw-col-3"><?= rpos_t('attributes_definition_values') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <input type="text" name="definition_value" value="" class="tw-input tw-input-sm" id="definition_value" data-rpos-attribute-value>
                    <span id="add_attribute_value" class="tw-input-group-addon tw-input-group-addon-sm tw-btn" role="button" tabindex="0" aria-label="<?= rpos_t('rpos_catalogue_add_value') ?>" title="<?= rpos_t('rpos_catalogue_add_value') ?>" data-rpos-attribute-add>
                        <span class="glyphicon glyphicon-plus-sign"></span>
                    </span>
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_type !== 'DROPDOWN' ? ' hidden' : '' ?>" data-rpos-attribute-row="list">
            <label for="definition_list_group" class="tw-form-label tw-col-3">&nbsp;</label>
            <div class="tw-col-8">
                <?= $values_html ?>
            </div>
        </div>

    </fieldset>
</form>
</div>
