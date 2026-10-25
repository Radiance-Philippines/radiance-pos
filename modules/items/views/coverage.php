<?php
/*
 * The item form's special discounts (#99, Item_coverage): which SC / PWD / NAAC / Solo Parent buyers get their discount
 * (and the VAT exemption) on this item: the same as its category (the default, Items > Categories), or its own marks.
 * A plain-words help line says what the law covers. Its own partial, put in the form with one line (views/form.php).
 * Reads $category (the item's), $category_marks (code => covered), $own (the item's own marks, or null: its category's).
 */
use Radiance\Pos\Coverage;

$rpos_L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$rpos_names = ['SC' => 'SC', 'PWD' => 'PWD', 'NAAC' => 'NAAC', 'SP' => 'Solo Parent'];
$rpos_covering = array_values(array_map(static fn (string $code): string => $rpos_names[$code], array_keys(array_filter($category_marks))));
$rpos_own = $own !== null;
$rpos_marks = $own ?? $category_marks;
?>
<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption rpos-cover-field" id="rpos-cover-field">
    <span class="tw-form-label tw-col-3 rf-caption-label" id="rpos-cover-label"><?= rpos_e($rpos_L('rpos_items_cover_heading')) ?></span>
    <div class="tw-col-8" role="radiogroup" aria-labelledby="rpos-cover-label">
        <label class="rpos-cover-choice">
            <input type="radio" name="rpos_cover_mode" value="category"<?= $rpos_own ? '' : ' checked' ?>>
            <span><?= rpos_e($rpos_L('rpos_items_cover_follow', $category !== '' ? $category : $rpos_L('rpos_items_cover_no_category'), $rpos_covering !== [] ? implode(', ', $rpos_covering) : $rpos_L('rpos_items_cover_nobody'))) ?></span>
        </label>
        <label class="rpos-cover-choice">
            <input type="radio" name="rpos_cover_mode" value="own"<?= $rpos_own ? ' checked' : '' ?>>
            <span><?= rpos_e($rpos_L('rpos_items_cover_own_choice')) ?></span>
        </label>
        <div class="rpos-cover-ticks">
            <?php foreach (Coverage::CODES as $rpos_code) : ?>
            <label class="rpos-cover-tick"><input type="checkbox" name="rpos_cover[<?= $rpos_code ?>]" value="1"<?= $rpos_marks[$rpos_code] ? ' checked' : '' ?>> <?= rpos_e($rpos_names[$rpos_code]) ?></label>
            <?php endforeach; ?>
        </div>
        <p class="rpos-cover-help"><?= rpos_e($rpos_L('rpos_items_cover_help')) ?> <a href="<?= rpos_e(rpos_url('items/categories')) ?>" target="_blank" rel="noopener"><?= rpos_e($rpos_L('rpos_items_cover_more')) ?></a></p>
    </div>
</div>
