<?php
/*
 * The supplier form (RadOSPOS views/suppliers/form.php): company (required), category, agency, the person fields,
 * account number, tax id. Posted with HTMX into the dialog; a problem comes back as this form again.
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
</form>
</div>
