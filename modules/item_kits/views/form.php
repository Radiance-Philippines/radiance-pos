<?php
/*
 * The kit form: Barcode, Item Kit Name, Kit Item (suggestions of kit-type items),
 * Discount Type, Discount, Price Option, Print Option, Description, Add Item (suggestions of items) and the kit's
 * items (Delete, Order, Item, Quantity; the order by dragging a line's handle, #254: its hidden item_kit_seq is the
 * line's place, 1, 2, 3…, public/js/rpos-catalogue.js). rpos-float.js floats the labels into the
 * fields. Posted with HTMX into the dialog; a problem comes back as this form again, with the messages
 * in #error_message_box and the fields marked .has-error.
 * @var int|null $item_kit_id
 * @var array<string, string> $values
 * @var list<array{item_id: int, name: string, kit_sequence: string, quantity: string}> $items
 * @var array<string, array{key: string, args: list<string>}> $errors
 */
$rpos_action = rpos_url('item_kits/save/' . ($item_kit_id ?? -1));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_v = static fn (string $field): string => rpos_e($values[$field] ?? '');
$rpos_radio = static fn (string $name, string $value, string $label_key) => '<label class="tw-radio-inline"><input type="radio" name="' . $name . '" value="' . $value . '"' . (($values[$name] ?? '') === $value ? ' checked="checked"' : '') . '> ' . rpos_t($label_key) . '</label>';
?>
<div id="item_kit_form_wrap" class="rpos-kit-form" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach (array_unique(array_map(static fn (array $e): string => Item_kit_rules::message($e), $errors)) as $rpos_field => $rpos_message) : ?>
    <li><label class="has-error"<?= $rpos_field !== '_' ? ' for="' . rpos_e((string) $rpos_field) . '"' : '' ?>><?= rpos_e($rpos_message) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($rpos_action) ?>" id="item_kit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#item_kit_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="item_kit_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('item_kit_number') ?>">
            <label for="item_kit_number" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_item_kit_number') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-barcode"></span></span>
                    <input type="text" name="item_kit_number" value="<?= $rpos_v('item_kit_number') ?>" id="item_kit_number" class="tw-input tw-input-sm">
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('name') ?>">
            <label for="name" class="required tw-form-label tw-col-3"><?= rpos_t('item_kits_name') ?></label>
            <div class="tw-col-8">
                <input type="text" name="name" value="<?= $rpos_v('name') ?>" id="name" class="tw-input tw-input-sm">
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('item_name') ?>">
            <label for="item_name" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_find_kit_item') ?></label>
            <div class="tw-col-8 rpos-kit-suggest-host">
                <div class="input-group tw-input-group tw-input-group-sm">
                    <input type="text" name="item_name" value="<?= $rpos_v('item_name') ?>" id="item_name" class="tw-input tw-input-sm" size="50" autocomplete="off"
                        role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="item_name_suggestions" data-rpos-kit-suggest="kit_item"
                        hx-get="<?= rpos_e(rpos_url('item_kits/suggest_kit_items')) ?>" hx-trigger="input changed delay:300ms" hx-target="#item_name_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                    <input type="hidden" name="kit_item_id" value="<?= $rpos_v('kit_item_id') ?>">
                </div>
                <div id="item_name_suggestions" class="rpos-kit-suggest" data-for="item_name"></div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('kit_discount_type') ?>">
            <label for="kit_discount_type" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_discount_type') ?></label>
            <div class="tw-col-8">
                <?= $rpos_radio('kit_discount_type', '0', 'item_kits_discount_percent') ?>
                <?= $rpos_radio('kit_discount_type', '1', 'item_kits_discount_fixed') ?>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('kit_discount') ?>">
            <label for="kit_discount" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_discount') ?></label>
            <div class="tw-col-3">
                <div class="input-group tw-input-group tw-input-group-sm">
                    <input type="text" name="kit_discount" value="<?= $rpos_v('kit_discount') ?>" size="5" maxlength="5" id="kit_discount" class="tw-input tw-input-sm" inputmode="decimal">
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('price_option') ?>">
            <label for="price_option" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_price_option') ?></label>
            <div class="tw-col-8">
                <?= $rpos_radio('price_option', '0', 'item_kits_kit_and_components') ?>
                <?= $rpos_radio('price_option', '1', 'item_kits_kit_only') ?>
                <?= $rpos_radio('price_option', '2', 'item_kits_kit_and_stock') ?>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('print_option') ?>">
            <label for="print_option" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_print_option') ?></label>
            <div class="tw-col-8">
                <?= $rpos_radio('print_option', '0', 'item_kits_all') ?>
                <?= $rpos_radio('print_option', '1', 'item_kits_priced_only') ?>
                <?= $rpos_radio('print_option', '2', 'item_kits_kit_only') ?>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('description') ?>">
            <label for="description" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_description') ?></label>
            <div class="tw-col-8">
                <textarea name="description" cols="40" rows="10" id="description" class="tw-input tw-input-sm"><?= "\n" . $rpos_v('description') ?></textarea>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="item" class="tw-form-label tw-col-3"><?= rpos_t('item_kits_add_item') ?></label>
            <div class="tw-col-8 rpos-kit-suggest-host">
                <input type="text" name="item" value="" id="item" class="tw-input tw-input-sm" autocomplete="off"
                    role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="item_suggestions" data-rpos-kit-suggest="item"
                    hx-get="<?= rpos_e(rpos_url('item_kits/suggest_items')) ?>" hx-trigger="input changed delay:300ms" hx-target="#item_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                <div id="item_suggestions" class="rpos-kit-suggest" data-for="item"></div>
            </div>
        </div>

        <p class="rpos-kit-hint" id="rpos_kit_drag_hint"><?= rpos_t('rpos_catalogue_kit_drag_hint') ?></p>
        <p class="rpos-sr" aria-live="polite" data-rpos-kit-live></p>
        <table id="item_kit_items" class="tw-data-table tw-data-table-striped tw-data-table-hover" data-rpos-kit-items
            data-delete-label="<?= rpos_t('common_delete') ?>" data-move-label="<?= rpos_t('rpos_catalogue_kit_move') ?>" data-moved-label="<?= rpos_t('rpos_catalogue_kit_moved') ?>" data-quantity-label="<?= rpos_t('item_kits_quantity') ?>">
            <thead>
                <tr>
                    <th width="10%"><?= rpos_t('common_delete') ?></th>
                    <th width="10%"><?= rpos_t('item_kits_sequence') ?></th>
                    <th width="60%"><?= rpos_t('item_kits_item') ?></th>
                    <th width="20%"><?= rpos_t('item_kits_quantity') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $rpos_n => $rpos_item) : $rpos_id = (int) $rpos_item['item_id']; ?>
                <tr data-rpos-kit-item="<?= $rpos_id ?>">
                    <td><a href="#" data-rpos-kit-remove aria-label="<?= rpos_t('common_delete') ?>"><span class="glyphicon glyphicon-trash"></span></a></td>
                    <td class="rpos-kit-order<?= $rpos_err('item_seq_' . $rpos_id) ?>"><button type="button" class="rpos-kit-grip" data-rpos-kit-grip aria-label="<?= rpos_e(str_replace('%1', $rpos_item['name'], \Radiance\Lang::line('rpos_catalogue_kit_move'))) ?>" aria-describedby="rpos_kit_drag_hint"><span class="rpos-kit-grip-dots" aria-hidden="true"></span><span class="rpos-kit-pos" data-rpos-kit-pos aria-hidden="true"><?= $rpos_n + 1 ?></span></button><input type="hidden" id="item_seq_<?= $rpos_id ?>" name="item_kit_seq[<?= $rpos_id ?>]" value="<?= rpos_e($rpos_item['kit_sequence']) ?>"></td>
                    <td><?= rpos_e($rpos_item['name']) ?></td>
                    <td class="<?= trim($rpos_err('item_qty_' . $rpos_id)) ?>"><input class="quantity tw-input tw-input-sm" id="item_qty_<?= $rpos_id ?>" name="item_kit_qty[<?= $rpos_id ?>]" value="<?= rpos_e($rpos_item['quantity']) ?>" inputmode="decimal" aria-label="<?= rpos_t('item_kits_quantity') ?>"></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </fieldset>
</form>
</div>
