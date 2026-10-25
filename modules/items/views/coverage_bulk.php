<?php
/*
 * Bulk Edit's special discounts (#99, Item_coverage): do nothing (the default), give every ticked item back to its
 * category's marks, or give them these marks of their own. Its own partial, put in views/bulk.php with one line.
 * Reads $chosen (what was posted, Item_coverage::parse(), or null).
 */
use Radiance\Pos\Coverage;

$rpos_L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$rpos_mode = $chosen['mode'] ?? '';
$rpos_marks = $chosen['marks'] ?? array_fill_keys(Coverage::CODES, true);
?>
<div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption rpos-cover-field" id="rpos-cover-bulk">
    <span class="tw-form-label tw-col-3 rf-caption-label" id="rpos-cover-bulk-label"><?= rpos_e($rpos_L('rpos_items_cover_heading')) ?></span>
    <div class="tw-col-8" role="radiogroup" aria-labelledby="rpos-cover-bulk-label">
        <label class="rpos-cover-choice"><input type="radio" name="rpos_cover_mode" value=""<?= $rpos_mode === '' ? ' checked' : '' ?>> <span><?= rpos_e($rpos_L('items_do_nothing')) ?></span></label>
        <label class="rpos-cover-choice"><input type="radio" name="rpos_cover_mode" value="category"<?= $rpos_mode === 'category' ? ' checked' : '' ?>> <span><?= rpos_e($rpos_L('rpos_items_cover_bulk_follow')) ?></span></label>
        <label class="rpos-cover-choice"><input type="radio" name="rpos_cover_mode" value="own"<?= $rpos_mode === 'own' ? ' checked' : '' ?>> <span><?= rpos_e($rpos_L('rpos_items_cover_bulk_own')) ?></span></label>
        <div class="rpos-cover-ticks">
            <?php foreach (Coverage::CODES as $rpos_code) : ?>
            <label class="rpos-cover-tick"><input type="checkbox" name="rpos_cover[<?= $rpos_code ?>]" value="1"<?= $rpos_marks[$rpos_code] ? ' checked' : '' ?>> <?= rpos_e($rpos_code === 'SP' ? 'Solo Parent' : $rpos_code) ?></label>
            <?php endforeach; ?>
        </div>
        <p class="rpos-cover-help"><?= rpos_e($rpos_L('rpos_items_cover_help')) ?></p>
    </div>
</div>
