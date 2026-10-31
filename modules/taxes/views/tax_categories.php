<?php
/*
 * The Tax Categories tab (RadOSPOS views/taxes/tax_categories.php + partial/tax_categories.php)
 */
?>
<form action="<?= rpos_e(rpos_url('taxes/save_tax_categories')) ?>" id="tax_categories_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('taxes/save_tax_categories')) ?>" hx-swap="none" hx-disabled-elt="find button[type=submit]" data-rpos-cat-form>
    <?= rpos_csrf_field() ?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <div id="required_fields_message"><?= rpos_t('common_fields_required_message') ?></div>
            <ul id="tax_categories_error_message_box" class="error_message_box" hidden></ul>

            <?= $categories_html ?>

            <button type="submit" name="submit_tax_categories" value="<?= rpos_t('common_submit') ?>" id="submit_tax_categories" class="tw-btn tw-btn-primary tw-btn-sm tw-float-right"><?= rpos_icon('save') ?><?= rpos_t('common_submit') ?></button>
        </fieldset>
    </div>
</form>
