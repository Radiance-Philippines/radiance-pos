<?php
/*
 * The tax code rows (RadOSPOS partial/tax_codes.php): "Tax Code n", then code, name, city, state, + and −, and the
 * row's id (-1 for a row added on the page). Redrawn after a save ($oob): the stored rows, or the posted ones with
 * what to fix marked (.has-error).
 * @var list<array{id: int|null, tax_code: string, tax_code_name: string, city: string, state: string}> $rows
 */
$rpos_bad = [];
foreach ($errors as $rpos_error) {
    $rpos_bad[$rpos_error['row']] = true;
}
?>
<div id="tax_codes" data-rpos-cat-rows="tax_code" data-rpos-cat-label="<?= rpos_t('taxes_tax_code') ?>"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
    <?php foreach ($rows as $rpos_i => $rpos_row) : $rpos_n = $rpos_i + 1; ?>
    <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= isset($rpos_bad[$rpos_i]) ? ' has-error' : '' ?>" style="display:block;" data-rpos-cat-row>
        <label for="tax_code_<?= $rpos_n ?>" class="tw-form-label tw-col-2"><?= rpos_t('taxes_tax_code') ?> <?= $rpos_n ?></label>
        <div class="tw-col-2">
            <input type="text" name="tax_code[]" value="<?= rpos_e($rpos_row['tax_code']) ?>" id="tax_code_<?= $rpos_n ?>" class="valid_chars tw-uppercase tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_code') ?>">
        </div>
        <div class="tw-col-2">
            <input type="text" name="tax_code_name[]" value="<?= rpos_e($rpos_row['tax_code_name']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_name') ?>" aria-label="<?= rpos_t('taxes_tax_code_name') ?>">
        </div>
        <div class="tw-col-2">
            <input type="text" name="city[]" value="<?= rpos_e($rpos_row['city']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_city') ?>" aria-label="<?= rpos_t('taxes_city') ?>">
        </div>
        <div class="tw-col-2">
            <input type="text" name="state[]" value="<?= rpos_e($rpos_row['state']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_state') ?>" aria-label="<?= rpos_t('taxes_state') ?>">
        </div>
        <?php $rpos_rows = 'tax_code'; require __DIR__ . '/row_buttons.php'; ?>
        <input type="hidden" name="tax_code_id[]" value="<?= $rpos_row['id'] !== null ? (int) $rpos_row['id'] : -1 ?>">
    </div>
    <?php endforeach; ?>
</div>
