<?php
/*
 * A recurring expense (#167): what it is, its category, the amount to suggest (blank: typed each time, for a bill that
 * changes), the payment to suggest, its branch (#211: Shop-wide or a branch, passed on to each expense recorded from
 * it), the days of the month it is due (ticked: 1 to 31, the last day) and the first day.
 * Posted with HTMX into the dialog; a problem comes back as this form again.
 * @var array<string, string> $branches '' => Shop-wide, then id => the branch's name
 * @var int|null $schedule_id
 * @var array<string, string> $values
 * @var array<string, int> $days the ticked days ("15", "last") as keys
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var array<int, string> $categories
 * @var array<string, string> $payment_options
 * @var string $currency_symbol
 * @var bool $currency_after
 */
$rpos_action = rpos_url('expenses/recurring_save/' . ($schedule_id ?? -1));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? ' has-error' : '';
$rpos_v = static fn (string $field): string => rpos_e((string) ($values[$field] ?? ''));
$rpos_addon = '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>';
$rpos_options = static function (array $options, string $selected): string {
    $html = '';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $selected ? ' selected="selected"' : '') . '>' . rpos_e((string) $label) . '</option>';
    }

    return $html;
};
?>
<div id="expenses_recurring_wrap" data-rpos-dialog-default="submit">
<?= $this->render_office('errors', ['errors' => $errors]) ?>
<form action="<?= rpos_e($rpos_action) ?>" id="expenses_recurring_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
    hx-post="<?= rpos_e($rpos_action) ?>" hx-target="#expenses_recurring_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <p class="rpos-expense-due-help"><?= rpos_t('rpos_expenses_recurring_form_help') ?></p>
    <fieldset>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('description') ?>">
            <label for="recurring_description" class="required tw-form-label tw-col-3"><?= rpos_t('rpos_expenses_recurring_what') ?></label>
            <div class="tw-col-8"><input type="text" name="description" id="recurring_description" value="<?= $rpos_v('description') ?>" class="tw-input tw-input-sm" maxlength="255"
                placeholder="<?= rpos_t('rpos_expenses_recurring_what_hint') ?>"></div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('expense_category_id') ?>">
            <label for="recurring_category" class="required tw-form-label tw-col-3"><?= rpos_t('expenses_categories_name') ?></label>
            <div class="tw-col-8"><select name="expense_category_id" id="recurring_category" class="tw-input"><?= $rpos_options($categories, (string) $values['expense_category_id']) ?></select></div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('amount') ?>">
            <label for="recurring_amount" class="tw-form-label tw-col-3"><?= rpos_t('rpos_expenses_recurring_amount') ?></label>
            <div class="tw-col-8">
                <div class="input-group tw-input-group tw-input-group-sm"><?= $currency_after ? '' : $rpos_addon ?><input type="text" name="amount" id="recurring_amount" value="<?= $rpos_v('amount') ?>" class="tw-input tw-input-sm" inputmode="decimal" placeholder="0.00"><?= $currency_after ? $rpos_addon : '' ?></div>
                <p class="help-block"><?= rpos_t('rpos_expenses_recurring_amount_help') ?></p>
            </div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('payment_type') ?>">
            <label for="recurring_payment" class="tw-form-label tw-col-3"><?= rpos_t('expenses_payment') ?></label>
            <div class="tw-col-8"><select name="payment_type" id="recurring_payment" class="tw-input"><?= $rpos_options($payment_options, (string) $values['payment_type']) ?></select></div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('location_id') ?>">
            <label for="recurring_location" class="tw-form-label tw-col-3"><?= rpos_t('rpos_expenses_branch') ?></label>
            <div class="tw-col-8">
                <select name="location_id" id="recurring_location" class="tw-input" aria-describedby="recurring_location_help"><?= $rpos_options($branches, (string) ($values['location_id'] ?? '')) ?></select>
                <p class="help-block" id="recurring_location_help"><?= rpos_t('rpos_expenses_recurring_branch_help') ?></p>
            </div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('day') ?>">
            <span class="required tw-form-label tw-col-3"><?= rpos_t('rpos_expenses_recurring_days') ?></span>
            <div class="tw-col-8 rpos-expense-days" role="group" aria-label="<?= rpos_t('rpos_expenses_recurring_days') ?>">
                <?php foreach (array_merge(array_map('strval', range(1, 31)), ['last']) as $rpos_d) : ?>
                    <label class="rpos-expense-day<?= $rpos_d === 'last' ? ' is-last' : '' ?>"><input type="checkbox" name="day[]" value="<?= $rpos_d ?>"<?= isset($days[$rpos_d]) ? ' checked' : '' ?>>
                        <span><?= $rpos_d === 'last' ? rpos_t('rpos_expenses_recurring_last') : $rpos_d ?></span></label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= $rpos_err('starts') ?>">
            <label for="recurring_starts" class="tw-form-label tw-col-3"><?= rpos_t('rpos_expenses_recurring_starts') ?></label>
            <div class="tw-col-5"><input type="date" name="starts" id="recurring_starts" value="<?= $rpos_v('starts') ?>" class="tw-input tw-input-sm"></div>
        </div>
    </fieldset>
</form>
</div>
