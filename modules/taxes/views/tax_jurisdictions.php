<?php
/*
 * The Tax Jurisdictions tab (RadOSPOS views/taxes/tax_jurisdictions.php + partial/tax_jurisdictions.php)
 */
?>
<form action="<?= rpos_e(rpos_url('taxes/save_tax_jurisdictions')) ?>" id="tax_jurisdictions_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('taxes/save_tax_jurisdictions')) ?>" hx-swap="none" hx-disabled-elt="find button[type=submit]" data-rpos-cat-form>
    <?= rpos_csrf_field() ?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>
            <ul id="tax_jurisdictions_error_message_box" class="error_message_box" hidden></ul>

            <?= $jurisdictions_html ?>

            <button type="submit" name="submit_tax_jurisdictions" value="<?= rpos_t('common_submit') ?>" id="submit_tax_jurisdictions" class="tw-btn tw-btn-primary tw-btn-sm tw-float-right"><?= rpos_icon('save') ?><?= rpos_t('common_submit') ?></button>
        </fieldset>
    </div>
</form>
