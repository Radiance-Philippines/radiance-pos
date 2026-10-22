<?php
/*
 * The cash-up form (RadOSPOS views/cashups/form.php): Cashups Info (Id n), Open Date, Opened By, Open Cash, In/Out
 * Cash, Close Date, Closed By, Closed Cash, Notes, Dues, Cards, Checks, Total (read-only, worked out as the amounts are
 * typed: Cashups::ajax_cashup_total), Description, and Deleted on a saved cash-up. The same markup and classes;
 * rpos-float.js floats the labels as radiance-float.js does; the calendar picks the dates, as the datetimepicker did.
 * @var int|null $cashup_id
 * @var array<string, mixed> $values
 * @var array<string, string> $iso the dates for the calendar (Y-m-d\TH:i:s)
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var array<int, string> $open_employees
 * @var array<int, string> $close_employees
 * @var string $currency_symbol
 * @var bool $currency_after
 * @var string $date_format
 */
$rpos_action = rpos_url('cashups/save/' . ($cashup_id ?? -1));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_v = static fn (string $field): string => rpos_e((string) ($values[$field] ?? ''));
$rpos_addon = '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>';
$rpos_money_row = static function (string $name, string $label_key, bool $readonly = false) use ($rpos_err, $rpos_v, $rpos_addon, $currency_after): string {
    return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm' . $rpos_err($name) . '">'
        . '<label for="' . $name . '" class="tw-form-label tw-col-3">' . rpos_t($label_key) . '</label>'
        . '<div class="tw-col-4"><div class="input-group tw-input-group tw-input-group-sm">' . ($currency_after ? '' : $rpos_addon)
        . '<input type="text" name="' . $name . '" value="' . $rpos_v($name) . '" id="' . $name . '" class="tw-input tw-input-sm" inputmode="decimal"'
        . ($readonly ? ' readonly="readonly"' : ' data-rpos-office-cashup-amount') . '>'
        . ($currency_after ? $rpos_addon : '') . '</div></div></div>';
};
$rpos_date_row = static function (string $name, string $label_key) use ($rpos_err, $rpos_v, $iso, $date_format): string {
    return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm' . $rpos_err($name) . '">'
        . '<label for="' . $name . '" class="required tw-form-label tw-col-3">' . rpos_t($label_key) . '</label>'
        . '<div class="tw-col-6"><div class="input-group tw-input-group">'
        . '<span class="tw-input-group-addon tw-input-group-addon-sm" data-rpos-office-datepick="' . $name . '" role="button" tabindex="-1" aria-label="' . rpos_t('rpos_office_pick_date') . '"><span class="glyphicon glyphicon-calendar"></span></span>'
        . '<input type="text" name="' . $name . '" value="' . $rpos_v($name) . '" id="' . $name . '" class="tw-input tw-input-sm datepicker" autocomplete="off" spellcheck="false"'
        . ' data-rpos-office-datetime="' . rpos_e($date_format) . '" data-iso="' . rpos_e($iso[$name]) . '">'
        . '</div></div></div>';
};
$rpos_select_row = static function (string $name, string $label_key, array $options) use ($rpos_err, $values): string {
    $html = '<div class="form-group tw-form-group form-group-sm tw-form-group-sm' . $rpos_err($name) . '">'
        . '<label for="' . $name . '" class="tw-form-label tw-col-3">' . rpos_t($label_key) . '</label>'
        . '<div class="tw-col-6"><select name="' . $name . '" id="' . $name . '" class="tw-input">';
    foreach ($options as $id => $label) {
        $html .= '<option value="' . (int) $id . '"' . ((string) $id === (string) $values[$name] ? ' selected="selected"' : '') . '>' . rpos_e($label) . '</option>';
    }

    return $html . '</select></div></div>';
};
?>
<div id="cashups_form_wrap" class="rpos-office-form" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $this->render_office('errors', ['errors' => $errors]) ?>

<form action="<?= rpos_e($rpos_action) ?>" id="cashups_edit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#cashups_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form
    data-rpos-office-cashup="<?= rpos_e(rpos_url('cashups/ajax_cashup_total')) ?>">
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="item_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="cash_ups_info" class="tw-form-label tw-col-3"><?= rpos_t('cashups_info') ?></label>
            <label for="cashup_id" class="tw-form-label tw-col-8" style="text-align:left"><?= $cashup_id !== null ? rpos_t('cashups_id') . ' ' . $cashup_id : '' ?></label>
        </div>

        <?= $rpos_date_row('open_date', 'cashups_open_date') ?>
        <?= $rpos_select_row('open_employee_id', 'cashups_open_employee', $open_employees) ?>
        <?= $rpos_money_row('open_amount_cash', 'cashups_open_amount_cash') ?>
        <?= $rpos_money_row('transfer_amount_cash', 'cashups_transfer_amount_cash') ?>
        <?= $rpos_date_row('close_date', 'cashups_close_date') ?>
        <?= $rpos_select_row('close_employee_id', 'cashups_close_employee', $close_employees) ?>
        <?= $rpos_money_row('closed_amount_cash', 'cashups_closed_amount_cash') ?>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="note" class="tw-form-label tw-col-3"><?= rpos_t('cashups_note') ?></label>
            <div class="tw-col-6">
                <input type="checkbox" name="note" value="1" id="note"<?= !empty($values['note']) ? ' checked="checked"' : '' ?>>
            </div>
        </div>

        <?= $rpos_money_row('closed_amount_due', 'cashups_closed_amount_due') ?>
        <?= $rpos_money_row('closed_amount_card', 'cashups_closed_amount_card') ?>
        <?= $rpos_money_row('closed_amount_check', 'cashups_closed_amount_check') ?>
        <?= $rpos_money_row('closed_amount_total', 'cashups_closed_amount_total', true) ?>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('description') ?>">
            <label for="description" class="tw-form-label tw-col-3"><?= rpos_t('cashups_description') ?></label>
            <div class="tw-col-6">
                <textarea name="description" cols="40" rows="10" id="description" class="tw-input tw-input-sm"><?= "\n" . $rpos_v('description') ?></textarea>
            </div>
        </div>

        <?php if ($cashup_id !== null) : ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="deleted" class="tw-form-label tw-col-3"><?= rpos_t('cashups_is_deleted') ?>:</label>
            <div class="tw-col-5">
                <input type="checkbox" name="deleted" value="1" id="deleted"<?= !empty($values['deleted']) ? ' checked="checked"' : '' ?>>
            </div>
        </div>
        <?php endif; ?>
    </fieldset>
</form>
</div>
