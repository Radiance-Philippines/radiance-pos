<?php
/*
 * The tax category rows (RadOSPOS partial/tax_categories.php): "Tax Category n", name, sequence, + and −, the id
 * @var list<array{id: int|null, tax_category: string, sequence_text: string}> $rows
 */
$rpos_bad = [];
foreach ($errors as $rpos_error) {
    $rpos_bad[$rpos_error['row']] = true;
}
?>
<div id="tax_categories" data-rpos-cat-rows="tax_category" data-rpos-cat-label="<?= rpos_t('taxes_tax_category') ?>"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
    <?php foreach ($rows as $rpos_i => $rpos_row) : $rpos_n = $rpos_i + 1; ?>
    <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= isset($rpos_bad[$rpos_i]) ? ' has-error' : '' ?>" style="display:block;" data-rpos-cat-row>
        <label for="tax_category_<?= $rpos_n ?>" class="tw-form-label tw-col-2"><?= rpos_t('taxes_tax_category') ?> <?= $rpos_n ?></label>
        <div class="tw-col-3">
            <input type="text" name="tax_category[]" value="<?= rpos_e($rpos_row['tax_category']) ?>" id="tax_category_<?= $rpos_n ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_tax_category_name') ?>">
        </div>
        <div class="tw-col-2">
            <input type="text" name="tax_group_sequence[]" value="<?= rpos_e($rpos_row['sequence_text']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_sequence') ?>" aria-label="<?= rpos_t('taxes_tax_group_sequence') ?>" inputmode="numeric">
        </div>
        <?php $rpos_rows = 'tax_category'; require __DIR__ . '/row_buttons.php'; ?>
        <input type="hidden" name="tax_category_id[]" value="<?= $rpos_row['id'] !== null ? (int) $rpos_row['id'] : -1 ?>">
    </div>
    <?php endforeach; ?>
</div>
