<?php
/*
 * The expense form: Expense Info (Id n), Date (required; the calendar picks it), Supplier (type to search, "Start Typing Supplier's name...", the red X removes the chosen
 * one), Tax Code, Amount (required), Tax, Payment Type, Category, Branch (#211: Shop-wide or a branch, a new expense
 * starting at the branch the person works at), Created By, Description, and Deleted on a saved expense. rpos-float.js floats the labels. Posted with HTMX
 * into the dialog; a problem comes back as this form again, with the messages in #error_message_box.
 * @var int|null $expense_id
 * @var array<string, mixed> $values
 * @var string $iso the date for the calendar (Y-m-d\TH:i:s)
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var array<string, string> $payment_options
 * @var array<int, string> $categories
 * @var array<int, string> $employees
 * @var array<string, string> $branches '' => Shop-wide, then id => the branch's name
 * @var string $currency_symbol
 * @var bool $currency_after
 * @var string $date_format
 * @var array{schedule_id: int, due_date: string}|null $due a due recurring expense being recorded (#167)
 * @var list<array> $wallets the shop's wallets while e-wallets are on (#212: "Paid from wallet"), [] off
 */
$rpos_action = rpos_url('expenses/save/' . ($expense_id ?? -1));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_v = static fn (string $field): string => rpos_e((string) ($values[$field] ?? ''));
$rpos_addon = '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>';
$rpos_money = static fn (string $name): string => '<div class="input-group tw-input-group tw-input-group-sm">' . ($currency_after ? '' : $rpos_addon)
    . '<input type="text" name="' . $name . '" value="' . $rpos_v($name) . '" id="' . $name . '" class="tw-input tw-input-sm" inputmode="decimal">'
    . ($currency_after ? $rpos_addon : '') . '</div>';
$rpos_options = static function (array $options, string $selected): string {
    $html = '';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $selected ? ' selected="selected"' : '') . '>' . rpos_e((string) $label) . '</option>';
    }

    return $html;
};
$rpos_hint = \Radiance\Lang::line('expenses_start_typing_supplier_name');
$rpos_has_supplier = (string) ($values['supplier_id'] ?? '') !== '';
?>
<div id="expenses_form_wrap" class="rpos-office-form" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $this->render_office('errors', ['errors' => $errors]) ?>

<form action="<?= rpos_e($rpos_action) ?>" id="expenses_edit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#expenses_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <?php if (!empty($due)) : ?>
        <input type="hidden" name="schedule_id" value="<?= (int) $due['schedule_id'] ?>">
        <input type="hidden" name="due_date" value="<?= rpos_e((string) $due['due_date']) ?>">
    <?php endif; ?>
    <fieldset id="item_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="expenses_info" class="tw-form-label tw-col-3"><?= rpos_t('expenses_info') ?></label>
            <label for="expenses_info_id" class="tw-form-label tw-col-8" style="text-align:left"><?= $expense_id !== null ? rpos_t('expenses_expense_id') . ' ' . $expense_id : '' ?></label>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('date') ?>">
            <label for="date" class="required tw-form-label tw-col-3"><?= rpos_t('expenses_date') ?></label>
            <div class="tw-col-6">
                <div class="input-group tw-input-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm" data-rpos-office-datepick="date" role="button" tabindex="-1" aria-label="<?= rpos_t('rpos_office_pick_date') ?>"><span class="glyphicon glyphicon-calendar"></span></span>
                    <input type="text" name="date" id="date" value="<?= $rpos_v('date') ?>" class="tw-input tw-input-sm datetime" readonly="readonly"
                        data-rpos-office-datetime="<?= rpos_e($date_format) ?>" data-iso="<?= rpos_e($iso) ?>">
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('supplier_name') ?>">
            <label for="supplier_name" class="tw-form-label tw-col-3"><?= rpos_t('expenses_supplier_name') ?></label>
            <div class="tw-col-6 rpos-office-suggest-host">
                <input type="text" name="supplier_name" id="supplier_name" value="<?= $rpos_has_supplier ? $rpos_v('supplier_name') : rpos_e($rpos_hint) ?>" class="tw-input tw-input-sm"<?= $rpos_has_supplier ? ' readonly="readonly"' : '' ?>
                    autocomplete="off" spellcheck="false" data-rpos-office-hint="<?= rpos_e($rpos_hint) ?>"
                    role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="supplier_name_suggestions" data-rpos-office-pick="supplier_id"
                    hx-get="<?= rpos_e(rpos_url('expenses/suggest_supplier')) ?>" hx-trigger="input changed delay:300ms" hx-target="#supplier_name_suggestions" hx-swap="innerHTML" hx-sync="this:replace"
                    hx-vals='js:{term: document.getElementById("supplier_name").value}'>
                <input type="hidden" name="supplier_id" id="supplier_id" value="<?= $rpos_v('supplier_id') ?>">
                <div id="supplier_name_suggestions" class="rpos-office-suggest" data-for="supplier_name"></div>
            </div>
            <div class="tw-col-2">
                <a id="remove_supplier_button" class="tw-btn tw-btn-danger tw-btn-sm" href="#" role="button" title="<?= rpos_t('rpos_office_remove_supplier') ?>" aria-label="<?= rpos_t('rpos_office_remove_supplier') ?>"<?= $rpos_has_supplier ? '' : ' style="display: none;"' ?>>
                    <span class="glyphicon glyphicon-remove"></span>
                </a>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('supplier_tax_code') ?>">
            <label for="supplier_tax_code" class="tw-form-label tw-col-3"><?= rpos_t('expenses_supplier_tax_code') ?></label>
            <div class="tw-col-6">
                <input type="text" name="supplier_tax_code" id="supplier_tax_code" value="<?= $rpos_v('supplier_tax_code') ?>" class="tw-input tw-input-sm">
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('amount') ?>">
            <label for="amount" class="required tw-form-label tw-col-3"><?= rpos_t('expenses_amount') ?></label>
            <div class="tw-col-6"><?= $rpos_money('amount') ?></div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('tax_amount') ?>">
            <label for="tax_amount" class="tw-form-label tw-col-3"><?= rpos_t('expenses_tax_amount') ?></label>
            <div class="tw-col-6"><?= $rpos_money('tax_amount') ?></div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('payment_type') ?>">
            <label for="payment_type" class="tw-form-label tw-col-3"><?= rpos_t('expenses_payment') ?></label>
            <div class="tw-col-6">
                <select name="payment_type" class="tw-input" id="payment_type"><?= $rpos_options($payment_options, (string) $values['payment_type']) ?></select>
            </div>
        </div>

<?php if (!empty($wallets)) : /* #212: "Paid from wallet": only that wallet goes down, never a drawer (#211) */ ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('wallet_id') ?>">
            <label for="wallet_id" class="tw-form-label tw-col-3"><?= rpos_t('rpos_ewallet_expense_wallet') ?></label>
            <div class="tw-col-6">
                <select name="wallet_id" id="wallet_id" class="tw-input" aria-describedby="wallet_id_help" data-rpos-ew-expense-wallet>
                    <option value="" data-type=""<?= (string) ($values['wallet_id'] ?? '') === '' ? ' selected="selected"' : '' ?>><?= rpos_t('rpos_ewallet_expense_none') ?></option>
                    <?php foreach ($wallets as $rpos_w) : ?>
                        <option value="<?= (int) $rpos_w['wallet_id'] ?>" data-type="<?= rpos_e((string) $rpos_w['payment_type']) ?>" data-branch="<?= (int) $rpos_w['location_id'] ?>"<?= (string) ($values['wallet_id'] ?? '') === (string) (int) $rpos_w['wallet_id'] ? ' selected="selected"' : '' ?>><?= rpos_e((string) $rpos_w['name'] . ' (' . $rpos_w['payment_type'] . ')') ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="help-block rpos-expense-branch-help" id="wallet_id_help"><?= rpos_t('rpos_ewallet_expense_help') ?></p>
            </div>
        </div>
<?php endif; ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('category') ?>">
            <label for="category" class="tw-form-label tw-col-3"><?= rpos_t('expenses_categories_name') ?></label>
            <div class="tw-col-6">
                <select name="expense_category_id" class="tw-input" id="category"><?= $rpos_options($categories, (string) $values['expense_category_id']) ?></select>
                <?php if ($categories === []) : ?>
                    <p class="help-block rpos-expense-no-category"><?= !empty($can_categories)
                        ? rpos_e(\Radiance\Lang::line('rpos_expenses_no_category')) . ' <a href="' . rpos_e(rpos_url('expenses_categories')) . '">' . rpos_t('module_expenses_categories') . ' →</a>'
                        : rpos_t('rpos_expenses_no_category_ask') ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('location_id') ?>">
            <label for="location_id" class="tw-form-label tw-col-3"><?= rpos_t('rpos_expenses_branch') ?></label>
            <div class="tw-col-6">
                <select name="location_id" id="location_id" class="tw-input" aria-describedby="location_id_help"><?= $rpos_options($branches, (string) ($values['location_id'] ?? '')) ?></select>
                <p class="help-block rpos-expense-branch-help" id="location_id_help"><?= rpos_t('rpos_expenses_branch_help') ?></p>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('employee_id') ?>">
            <label for="employee_id" class="tw-form-label tw-col-3"><?= rpos_t('expenses_employee') ?></label>
            <div class="tw-col-6">
                <select name="employee_id" id="employee_id" class="tw-input"><?= $rpos_options($employees, (string) $values['employee_id']) ?></select>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('description') ?>">
            <label for="description" class="tw-form-label tw-col-3"><?= rpos_t('expenses_description') ?></label>
            <div class="tw-col-6">
                <textarea name="description" cols="40" rows="10" id="description" class="tw-input tw-input-sm"><?= "\n" . $rpos_v('description') ?></textarea>
            </div>
        </div>

        <?php if ($expense_id !== null) : ?>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <label for="deleted" class="tw-form-label tw-col-3"><?= rpos_t('expenses_is_deleted') ?>:</label>
            <div class="tw-col-5">
                <input type="checkbox" name="deleted" value="1" id="deleted"<?= !empty($values['deleted']) ? ' checked="checked"' : '' ?>>
            </div>
        </div>
        <?php endif; ?>
    </fieldset>
</form>
</div>
