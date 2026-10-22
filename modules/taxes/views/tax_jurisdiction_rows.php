<?php
/*
 * The tax jurisdiction rows (RadOSPOS partial/tax_jurisdictions.php): "Tax Jurisdiction n", name, tax group, tax type,
 * reporting authority, group sequence, cascade sequence, + and −, the id
 * @var list<array{id: int|null, jurisdiction_name: string, tax_group: string, type_text: string, reporting_authority: string, sequence_text: string, cascade_text: string}> $rows
 * @var array<string, string> $tax_types
 */
$rpos_bad = [];
foreach ($errors as $rpos_error) {
    $rpos_bad[$rpos_error['row']] = true;
}
?>
<div id="tax_jurisdictions" data-rpos-cat-rows="tax_jurisdiction" data-rpos-cat-label="<?= rpos_t('taxes_tax_jurisdiction') ?>"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
    <?php foreach ($rows as $rpos_i => $rpos_row) : $rpos_n = $rpos_i + 1; ?>
    <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= isset($rpos_bad[$rpos_i]) ? ' has-error' : '' ?>" style="display:block;" data-rpos-cat-row>
        <label for="jurisdiction_name_<?= $rpos_n ?>" class="tw-form-label tw-col-2"><?= rpos_t('taxes_tax_jurisdiction') ?> <?= $rpos_n ?></label>
        <div class="tw-col-2">
            <input type="text" name="jurisdiction_name[]" value="<?= rpos_e($rpos_row['jurisdiction_name']) ?>" id="jurisdiction_name_<?= $rpos_n ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_jurisdiction_name') ?>">
        </div>
        <div class="tw-col-1">
            <input type="text" name="tax_group[]" value="<?= rpos_e($rpos_row['tax_group']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_tax_group') ?>" aria-label="<?= rpos_t('taxes_tax_group') ?>">
        </div>
        <div class="tw-col-2">
            <select name="tax_type[]" class="tw-input" aria-label="<?= rpos_t('taxes_tax_type') ?>">
                <?php foreach ($tax_types as $rpos_value => $rpos_text) : ?>
                <option value="<?= rpos_e((string) $rpos_value) ?>"<?= (string) $rpos_value === $rpos_row['type_text'] ? ' selected="selected"' : '' ?>><?= rpos_e($rpos_text) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="tw-col-2">
            <input type="text" name="reporting_authority[]" value="<?= rpos_e($rpos_row['reporting_authority']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_reporting_authority') ?>" aria-label="<?= rpos_t('taxes_reporting_authority') ?>">
        </div>
        <div class="tw-col-1">
            <input type="text" name="tax_group_sequence[]" value="<?= rpos_e($rpos_row['sequence_text']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_sequence') ?>" aria-label="<?= rpos_t('taxes_tax_group_sequence') ?>" inputmode="numeric">
        </div>
        <div class="tw-col-1">
            <input type="text" name="cascade_sequence[]" value="<?= rpos_e($rpos_row['cascade_text']) ?>" class="valid_chars tw-input tw-input-sm" placeholder="<?= rpos_t('taxes_cascade_sequence') ?>" aria-label="<?= rpos_t('taxes_cascade_sequence') ?>" inputmode="numeric">
        </div>
        <?php $rpos_rows = 'tax_jurisdiction'; require __DIR__ . '/row_buttons.php'; ?>
        <input type="hidden" name="jurisdiction_id[]" value="<?= $rpos_row['id'] !== null ? (int) $rpos_row['id'] : -1 ?>">
    </div>
    <?php endforeach; ?>
</div>
