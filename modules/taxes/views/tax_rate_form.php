<?php
/*
 * The tax rate form (RadOSPOS views/taxes/tax_rates_form.php): tax code, category, jurisdiction, the rate (%) and its
 * rounding. Posted with HTMX into the dialog; a problem comes back as this form again, with the messages in
 * #error_message_box and the fields marked .has-error.
 * @var int|null $id
 * @var array<string, string> $values
 * @var array<string, array{key: string, args: list<string>}> $errors
 */
$rpos_action = rpos_url('taxes/save/' . ($id ?? -1));
$rpos_has_error = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_select = static function (string $name, string $label_key, array $options, string $selected) use ($rpos_has_error): string {
    $html = '<div class="form-group tw-form-group form-group-sm tw-form-group-sm' . $rpos_has_error($name) . '">'
        . '<label for="' . rpos_e($name) . '" class="tw-form-label tw-col-3">' . rpos_t($label_key) . '</label>'
        . '<div class="tw-col-5"><select name="' . rpos_e($name) . '" id="' . rpos_e($name) . '" class="tw-input tw-input-sm">';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $selected ? ' selected="selected"' : '') . '>' . rpos_e((string) $text) . '</option>';
    }

    return $html . '</select></div></div>';
};
?>
<div id="tax_rate_form_wrap" data-rpos-dialog-default="submit">
<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach ($errors as $rpos_field => $rpos_error) : ?>
    <li><label class="has-error"<?= $rpos_field !== '_' ? ' for="' . rpos_e((string) $rpos_field) . '"' : '' ?>><?= rpos_e(Tax_rules::message($rpos_error)) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e($rpos_action) ?>" id="tax_code_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#tax_rate_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="tax_rate_info">
        <?= $rpos_select('rate_tax_code_id', 'taxes_tax_code', $code_options, $values['rate_tax_code_id']) ?>

        <?= $rpos_select('rate_tax_category_id', 'taxes_tax_category', $category_options, $values['rate_tax_category_id']) ?>

        <?= $rpos_select('rate_jurisdiction_id', 'taxes_tax_jurisdiction', $jurisdiction_options, $values['rate_jurisdiction_id']) ?>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_has_error('tax_rate') ?>">
            <label for="tax_rate" class="tw-form-label tw-col-3"><?= rpos_t('taxes_tax_rate') ?></label>
            <div class="tw-col-5 input-group tw-input-group" style="padding-left:15px;">
                <input type="text" name="tax_rate" value="<?= rpos_e($values['tax_rate']) ?>" id="tax_rate" class="tw-input tw-input-sm tw-uppercase" inputmode="decimal" autocomplete="off">
                <span class="tw-input-group-addon tw-input-group-addon-sm">%</span>
            </div>
        </div>

        <?= $rpos_select('tax_rounding_code', 'taxes_tax_rounding', $rounding_options, $values['tax_rounding_code']) ?>
    </fieldset>
</form>
</div>
