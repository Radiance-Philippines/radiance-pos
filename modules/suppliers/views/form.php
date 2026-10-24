<?php
/*
 * The supplier form (RadOSPOS views/suppliers/form.php): company (required), category, agency, the person fields,
 * account number, tax id, then radiance-pos's BIR fields (#74). Posted with HTMX into the dialog; a problem comes back
 * as this form again.
 */
$v = static fn (string $field): string => rpos_e(isset($values[$field]) ? (string) $values[$field] : '');
$row = static fn (string $field): string => 'form-group tw-form-group form-group-sm tw-form-group-sm' . (isset($errors[$field]) ? ' has-error' : '');
$action = rpos_url('suppliers/save' . ($person_id !== null ? '/' . $person_id : ''));
$category = isset($values['category']) && (string) $values['category'] !== '' ? (string) (int) $values['category'] : '0';
?>
<div id="supplier_form_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>

<?= $error_box ?>

<form action="<?= rpos_e($action) ?>" id="supplier_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e($action) ?>" hx-target="#supplier_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="supplier_basic_info">
        <div class="<?= $row('company_name') ?>">
            <label for="company_name_input" class="required tw-form-label tw-col-3"><?= rpos_t('suppliers_company_name') ?></label>
            <div class="tw-col-8">
                <input type="text" name="company_name" value="<?= $v('company_name') ?>" id="company_name_input" class="tw-input tw-input-sm">
            </div>
        </div>

        <div class="<?= $row('category') ?>">
            <label for="category" class="required tw-form-label tw-col-3"><?= rpos_t('suppliers_category') ?></label>
            <div class="tw-col-6">
                <select name="category" class="tw-input" id="category">
                    <option value="0"<?= $category === '0' ? ' selected="selected"' : '' ?>><?= rpos_t('suppliers_goods') ?></option>
                    <option value="1"<?= $category === '1' ? ' selected="selected"' : '' ?>><?= rpos_t('suppliers_cost') ?></option>
                </select>
            </div>
        </div>

        <div class="<?= $row('agency_name') ?>">
            <label for="agency_name_input" class="tw-form-label tw-col-3"><?= rpos_t('suppliers_agency_name') ?></label>
            <div class="tw-col-8">
                <input type="text" name="agency_name" value="<?= $v('agency_name') ?>" id="agency_name_input" class="tw-input tw-input-sm">
            </div>
        </div>

        <?= $basic_info ?>

        <div class="<?= $row('account_number') ?>">
            <label for="account_number" class="tw-form-label tw-col-3"><?= rpos_t('suppliers_account_number') ?></label>
            <div class="tw-col-8">
                <input type="text" name="account_number" value="<?= $v('account_number') ?>" id="account_number" class="tw-input tw-input-sm">
            </div>
        </div>

        <div class="<?= $row('tax_id') ?>">
            <label for="tax_id" class="tw-form-label tw-col-3"><?= rpos_t('suppliers_tax_id') ?></label>
            <div class="tw-col-8">
                <input type="text" name="tax_id" value="<?= $v('tax_id') ?>" id="tax_id" class="tw-input tw-input-sm">
            </div>
        </div>
    </fieldset>

    <?php /* BIR Form 2307 and the 2550Q worksheet (#74): what BIR needs to know about the supplier, kept in rpos_bir_suppliers */ ?>
    <fieldset id="supplier_bir_info" class="rpos-supplier-bir">
        <legend class="rpos-supplier-bir-legend"><?= rpos_t('rpos_bir_supplier_heading') ?></legend>
        <p class="rpos-supplier-bir-help"><?= rpos_t('rpos_bir_supplier_help') ?></p>
        <?php foreach ([
            'bir_payee_type' => ['rpos_bir_supplier_payee_type', Supplier_rules::PAYEE_TYPES],
            'bir_vat_status' => ['rpos_bir_supplier_vat_status', Supplier_rules::VAT_STATUSES],
        ] as $rpos_field => [$rpos_label, $rpos_options]) : ?>
            <div class="<?= $row($rpos_field) ?>">
                <label for="<?= $rpos_field ?>" class="tw-form-label tw-col-3"><?= rpos_t($rpos_label) ?></label>
                <div class="tw-col-6">
                    <select name="<?= $rpos_field ?>" id="<?= $rpos_field ?>" class="tw-input">
                        <?php foreach ($rpos_options as $rpos_value => $rpos_text) : ?>
                            <option value="<?= rpos_e((string) $rpos_value) ?>"<?= (string) $rpos_value === (string) ($values[$rpos_field] ?? '') ? ' selected="selected"' : '' ?>><?= rpos_t($rpos_text) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        <?php endforeach; ?>

        <div class="<?= $row('bir_atc') ?>">
            <label for="bir_atc" class="tw-form-label tw-col-3"><?= rpos_t('rpos_bir_supplier_atc') ?></label>
            <div class="tw-col-8">
                <select name="bir_atc" id="bir_atc" class="tw-input">
                    <option value=""><?= rpos_t('rpos_bir_supplier_atc_none') ?></option>
                    <?php foreach (Bir_atc::CODES as $rpos_code => $rpos_atc) : ?>
                        <option value="<?= rpos_e($rpos_code) ?>"<?= $rpos_code === (string) ($values['bir_atc'] ?? '') ? ' selected="selected"' : '' ?>><?= rpos_e($rpos_code . ' · ' . Bir_atc::rate_text($rpos_code) . ' · ' . \Radiance\Lang::line($rpos_atc['kind']) . ' · ' . \Radiance\Lang::line($rpos_atc['payee'] === 'I' ? 'rpos_bir_payee_individual' : 'rpos_bir_payee_corporation')) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <?php foreach ([
            'bir_registered_name' => ['rpos_bir_supplier_registered_name', 'tw-col-8', 'rpos_bir_supplier_registered_name_help'],
            'bir_registered_address' => ['rpos_bir_supplier_registered_address', 'tw-col-8', 'rpos_bir_supplier_registered_address_help'],
            'bir_zip' => ['rpos_bir_supplier_zip', 'tw-col-4', null],
        ] as $rpos_field => [$rpos_label, $rpos_col, $rpos_help]) : ?>
            <div class="<?= $row($rpos_field) ?>">
                <label for="<?= $rpos_field ?>" class="tw-form-label tw-col-3"><?= rpos_t($rpos_label) ?></label>
                <div class="<?= $rpos_col ?>">
                    <input type="text" name="<?= $rpos_field ?>" value="<?= $v($rpos_field) ?>" id="<?= $rpos_field ?>" class="tw-input tw-input-sm"<?= $rpos_field === 'bir_zip' ? ' inputmode="numeric" maxlength="4"' : '' ?><?= $rpos_help !== null ? ' placeholder="' . rpos_t($rpos_help) . '"' : '' ?>>
                </div>
            </div>
        <?php endforeach; ?>
    </fieldset>
</form>
</div>
