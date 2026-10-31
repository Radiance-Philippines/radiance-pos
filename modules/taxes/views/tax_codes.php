<?php
/*
 * The Tax Codes tab (RadOSPOS views/taxes/tax_codes.php): its rows (partial/tax_codes.php), + adds a row after the
 * one clicked, − removes one; Submit saves them all (Taxes::save_tax_codes) and the answer redraws the rows.
 */
?>
<form action="<?= rpos_e(rpos_url('taxes/save_tax_codes')) ?>" id="tax_codes_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('taxes/save_tax_codes')) ?>" hx-swap="none" hx-disabled-elt="find button[type=submit]" data-rpos-cat-form>
    <?= rpos_csrf_field() ?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>
            <ul id="tax_codes_error_message_box" class="error_message_box" hidden></ul>

            <?= $codes_html ?>

            <button type="submit" name="submit_tax_codes" value="<?= rpos_t('common_submit') ?>" id="submit_tax_codes" class="tw-btn tw-btn-primary tw-btn-sm tw-float-right"><?= rpos_icon('save') ?><?= rpos_t('common_submit') ?></button>
        </fieldset>
    </div>
</form>
