<?php
/*
 * The customer form (RadOSPOS views/customers/form.php): the Information tab (consent, the person fields, discount
 * type, the discount code (SC, PWD, NAAC, Solo Parent) with its read-only discount, company, account #, tax id, the rewards package and
 * points when rewards are on, taxable, the tax code with destination-based tax, the date and the employee who added
 * the customer), the Stats tab when the customer has completed sales, the MailChimp tab when the shop's list knows them.
 * Posted with HTMX into the dialog; a problem comes back as this form again.
 */
$f = static fn (string $field): string => rpos_e((string) ($fields[$field] ?? ''));
$row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
$action = rpos_url('customers/save' . ($person_id !== null ? '/' . $person_id : ''));
$coded = isset(\Radiance\Pos\DiscountBuyer::PERCENT[$fields['discount_code']]);
$money = static function (string $name, string $label, string $value) use ($currency_symbol, $currency_after): string {
    $addon = '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>';

    return '<div class="form-group tw-form-group form-group-sm tw-form-group-sm">'
        . '<label for="' . $name . '" class="tw-form-label tw-col-3">' . rpos_t($label) . '</label>'
        . '<div class="tw-col-4"><div class="input-group tw-input-group tw-input-group-sm">'
        . ($currency_after ? '' : $addon)
        . '<input type="text" name="' . $name . '" value="' . rpos_e($value) . '" id="' . $name . '" class="tw-input tw-input-sm" disabled="">'
        . ($currency_after ? $addon : '')
        . '</div></div></div>';
};
$readonly = static fn (string $name, string $label, string $value, string $col = 'tw-col-4'): string => '<div class="form-group tw-form-group form-group-sm tw-form-group-sm">'
    . '<label for="' . $name . '" class="tw-form-label tw-col-3">' . rpos_t($label) . '</label>'
    . '<div class="' . $col . '"><input type="text" name="' . $name . '" value="' . rpos_e($value) . '" id="' . $name . '" class="tw-input tw-input-sm" disabled=""></div></div>';
?>
<div id="customer_form_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $error_box ?>

<form action="<?= rpos_e($action) ?>" id="customer_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e($action) ?>" hx-target="#customer_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <ul class="tw-tabs tw-tabs-justified" data-tabs="tabs">
        <li class="active" role="presentation">
            <a data-toggle="tab" href="#customer_basic_info"><?= rpos_t('customers_basic_information') ?></a>
        </li>
        <?php if ($stats !== null) : ?>
        <li role="presentation">
            <a data-toggle="tab" href="#customer_stats_info"><?= rpos_t('customers_stats_info') ?></a>
        </li>
        <?php endif; ?>
        <?php if ($mailchimp !== null) : ?>
        <li role="presentation">
            <a data-toggle="tab" href="#customer_mailchimp_info"><?= rpos_t('customers_mailchimp_info') ?></a>
        </li>
        <?php endif; ?>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade in active" id="customer_basic_info">
            <fieldset>
                <div class="<?= $row('consent') ?>">
                    <label for="consent" class="required tw-form-label tw-col-3"><?= rpos_t('customers_consent') ?></label>
                    <div class="tw-col-1">
                        <input type="checkbox" name="consent" value="1" id="consent"<?= $fields['consent'] ? ' checked="checked"' : '' ?>>
                    </div>
                </div>

                <?= $basic_info ?>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="discount_type" class="tw-form-label tw-col-3"><?= rpos_t('customers_discount_type') ?></label>
                    <div class="tw-col-8">
                        <label class="tw-radio-inline">
                            <input type="radio" name="discount_type" value="0" id="discount_type"<?= $fields['discount_type'] !== '1' || $coded ? ' checked="checked"' : '' ?>> <?= rpos_t('customers_discount_percent') ?>
                        </label>
                        <label class="tw-radio-inline">
                            <input type="radio" name="discount_type" value="1" id="discount_type_fixed"<?= $fields['discount_type'] === '1' && !$coded ? ' checked="checked"' : '' ?><?= $coded ? ' disabled' : '' ?>> <?= rpos_t('customers_discount_fixed') ?>
                        </label>
                    </div>
                </div>

                <!-- AV336IV10 - R1 -->
                <div class="<?= $row('discount_code') ?>">
                    <label for="discount_code" class="tw-form-label tw-col-3"><?= rpos_t('customers_discount_code') ?></label>
                    <div class="tw-col-7">
                        <div class="input-group tw-input-group tw-input-group-sm">
                            <select name="discount_code" id="discount_code" class="tw-input">
                                <?php foreach (Customer_rules::DISCOUNT_CODES as $code => $text) : ?>
                                <?php // what the code puts in the discount box (public/js/rpos-people.js) ?>
                                <option value="<?= rpos_e($code) ?>" data-rpos-discount="<?= rpos_e(\Radiance\Money::to_decimal(Customer_rules::implied($code), 2)) ?>"<?= $code === $fields['discount_code'] ? ' selected="selected"' : '' ?>><?= rpos_e($text) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="<?= $row('discount') ?>">
                    <label for="discount" class="tw-form-label tw-col-3"><?= rpos_t('customers_discount') ?></label>
                    <div class="tw-col-3">
                        <div class="input-group tw-input-group tw-input-group-sm">
                            <input type="text" name="discount" value="<?= $f('discount') ?>" id="discount" class="tw-input tw-input-sm" onclick="this.select();" readonly="true">
                        </div>
                    </div>
                </div>

                <div class="<?= $row('company_name') ?>">
                    <label for="company_name" class="tw-form-label tw-col-3"><?= rpos_t('customers_company_name') ?></label>
                    <div class="tw-col-8">
                        <input type="text" name="company_name" value="<?= $f('company_name') ?>" id="company_name" class="tw-input tw-input-sm">
                    </div>
                </div>

                <div class="<?= $row('account_number') ?>">
                    <label for="account_number" class="tw-form-label tw-col-3"><?= rpos_t('customers_account_number') ?></label>
                    <div class="tw-col-4">
                        <input type="text" name="account_number" value="<?= $f('account_number') ?>" id="account_number" class="tw-input tw-input-sm">
                    </div>
                </div>

                <div class="<?= $row('tax_id') ?>">
                    <label for="tax_id" class="tw-form-label tw-col-3"><?= rpos_t('customers_tax_id') ?></label>
                    <div class="tw-col-4">
                        <input type="text" name="tax_id" value="<?= $f('tax_id') ?>" id="tax_id" class="tw-input tw-input-sm">
                    </div>
                </div>

                <?php if ($rewards) : ?>
                <div class="<?= $row('package_id') ?>">
                    <label for="package_id" class="tw-form-label tw-col-3"><?= rpos_t('rewards_package') ?></label>
                    <div class="tw-col-8">
                        <select name="package_id" id="package_id" class="tw-input">
                            <?php foreach ($packages as $package_id => $package_name) : ?>
                            <option value="<?= rpos_e((string) $package_id) ?>"<?= (string) $package_id === $fields['package_id'] ? ' selected="selected"' : '' ?>><?= rpos_e($package_name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <?= $readonly('available_points', 'customers_available_points', $points) ?>
                <?php endif; ?>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="taxable" class="tw-form-label tw-col-3"><?= rpos_t('customers_taxable') ?></label>
                    <div class="tw-col-1">
                        <input type="checkbox" name="taxable" value="1" id="taxable"<?= $fields['taxable'] ? ' checked="checked"' : '' ?>>
                    </div>
                </div>

                <?php if ($destination_tax) : ?>
                <div class="<?= $row('sales_tax_code_name') ?>">
                    <label for="sales_tax_code_name" class="tw-form-label tw-col-3"><?= rpos_t('customers_tax_code') ?></label>
                    <div class="tw-col-8">
                        <div class="input-group tw-input-group tw-input-group-sm">
                            <input type="text" name="sales_tax_code_name" value="<?= $f('sales_tax_code_name') ?>" id="sales_tax_code_name" class="tw-input tw-input-sm" size="50" list="rpos_sales_tax_codes" autocomplete="off">
                            <input type="hidden" name="sales_tax_code_id" value="<?= $f('sales_tax_code_id') ?>">
                        </div>
                        <datalist id="rpos_sales_tax_codes">
                            <?php foreach ($tax_codes as $tax_code_id => $label) : ?>
                            <option value="<?= rpos_e($label) ?>" data-id="<?= (int) $tax_code_id ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                </div>
                <?php endif; ?>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="datetime" class="tw-form-label tw-col-3"><?= rpos_t('customers_date') ?></label>
                    <div class="tw-col-8">
                        <div class="input-group tw-input-group">
                            <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-calendar"></span></span>
                            <input type="text" name="date" value="<?= rpos_e($date_text) ?>" id="datetime" class="tw-input tw-input-sm" readonly="true">
                        </div>
                    </div>
                </div>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="employee" class="tw-form-label tw-col-3"><?= rpos_t('customers_employee') ?></label>
                    <div class="tw-col-8">
                        <input type="text" name="employee" value="<?= rpos_e($employee) ?>" id="employee" class="tw-input tw-input-sm" readonly="true">
                    </div>
                </div>
            </fieldset>
        </div>

        <?php if ($stats !== null) : ?>
        <div class="tab-pane" id="customer_stats_info">
            <fieldset>
                <?= $money('total', 'customers_total', $amount($stats['total'])) ?>
                <?= $money('max', 'customers_max', $amount($stats['max'])) ?>
                <?= $money('min', 'customers_min', $amount($stats['min'])) ?>
                <?= $money('average', 'customers_average', $amount_micro($stats['average_micro'])) ?>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="quantity" class="tw-form-label tw-col-3"><?= rpos_t('customers_quantity') ?></label>
                    <div class="tw-col-4">
                        <div class="input-group tw-input-group tw-input-group-sm">
                            <input type="text" name="quantity" value="<?= rpos_e($stats['quantity']) ?>" id="quantity" class="tw-input tw-input-sm" disabled="">
                        </div>
                    </div>
                </div>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="avg_discount" class="tw-form-label tw-col-3"><?= rpos_t('customers_avg_discount') ?></label>
                    <div class="tw-col-3">
                        <div class="input-group tw-input-group tw-input-group-sm">
                            <input type="text" name="avg_discount" value="<?= rpos_e($stats['avg_discount']) ?>" id="avg_discount" class="tw-input tw-input-sm" disabled="">
                            <span class="tw-input-group-addon tw-input-group-addon-sm"><b>%</b></span>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>
        <?php endif; ?>

        <?php if ($mailchimp !== null) : ?>
        <?php $member = $mailchimp['member']; $activity = $mailchimp['activity']; ?>
        <div class="tab-pane" id="customer_mailchimp_info">
            <input type="hidden" name="mailchimp_shown" value="1">
            <fieldset>
                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="mailchimp_status" class="tw-form-label tw-col-3"><?= rpos_t('customers_mailchimp_status') ?></label>
                    <div class="tw-col-4">
                        <select name="mailchimp_status" id="mailchimp_status" class="tw-input tw-input-sm">
                            <?php foreach (Customer_rules::MAILCHIMP_STATUSES as $status) : ?>
                            <option value="<?= $status ?>"<?= $status === (string) ($member['status'] ?? '') ? ' selected="selected"' : '' ?>><?= $status ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                    <label for="mailchimp_vip" class="tw-form-label tw-col-3"><?= rpos_t('customers_mailchimp_vip') ?></label>
                    <div class="tw-col-1">
                        <input type="checkbox" name="mailchimp_vip" value="1" id="mailchimp_vip"<?= !empty($member['vip']) ? ' checked="checked"' : '' ?>>
                    </div>
                </div>

                <?= $readonly('mailchimp_member_rating', 'customers_mailchimp_member_rating', is_scalar($member['member_rating'] ?? null) ? (string) $member['member_rating'] : '') ?>
                <?= $readonly('mailchimp_activity_total', 'customers_mailchimp_activity_total', (string) $activity['total']) ?>
                <?= $readonly('mailchimp_activity_lastopen', 'customers_mailchimp_activity_lastopen', $activity['lastopen']) ?>
                <?= $readonly('mailchimp_activity_open', 'customers_mailchimp_activity_open', (string) $activity['open']) ?>
                <?= $readonly('mailchimp_activity_click', 'customers_mailchimp_activity_click', (string) $activity['click']) ?>
                <?= $readonly('mailchimp_activity_unopen', 'customers_mailchimp_activity_unopen', (string) $activity['unopen']) ?>
                <?= $readonly('mailchimp_email_client', 'customers_mailchimp_email_client', is_scalar($member['email_client'] ?? null) ? (string) $member['email_client'] : '') ?>
            </fieldset>
        </div>
        <?php endif; ?>
    </div>
</form>
</div>
