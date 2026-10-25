<?php
/*
 * "Make VAT-exempt" on the ticked items (#101; the Items toolbar, best with the "Suggested VAT-exempt" filter): the
 * ticked items that are suggestions now (Vat_exempt_store: on the FDA's list and charged 12% VAT), each with the list
 * entry it matched, its price now and without the VAT inside; the one question for all of them (keep the shelf price
 * or lower it by the VAT inside); optionally every suggestion of the shop, not only the ticked ones. The ticked items
 * that are not suggestions are counted and left as they are. Reads $rows (item, match, prices), $ids, $skipped,
 * $all_count, $choice, $all, $errors, $destination, $category.
 */
$rpos_money = static fn (int $c): string => \Radiance\Money::format($c);
$rpos_inside = array_sum(array_map(static fn (array $r): int => $r['prices']['inside'], $rows));
?>
<link rel="stylesheet" href="<?= rpos_e(rpos_asset('css/rpos-vat-exempt.css')) ?>">
<div id="vat_exempt_bulk_wrap" class="rpos-vatx-bulk" data-rpos-dialog-default="submit">
<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : '' ?>>
    <?php foreach (array_unique($errors) as $message) : ?>
    <li><label class="has-error"><?= rpos_t($message, Vat_exempt_store::CATEGORY) ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?= rpos_e(rpos_url('items/vat_exempt_bulk_save')) ?>" id="vat_exempt_bulk_form" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('items/vat_exempt_bulk_save')) ?>" hx-target="#vat_exempt_bulk_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <?php foreach ($ids as $rpos_id) : ?>
    <input type="hidden" name="ids[]" value="<?= (int) $rpos_id ?>">
    <?php endforeach; ?>

    <p class="rpos-vatx-law"><?= rpos_t('rpos_vat_exempt_law') ?></p>
    <?php if ($rows === []) : ?>
    <p class="rpos-vatx-quiet"><?= rpos_t('rpos_vat_exempt_bulk_none') ?></p>
    <?php else : ?>
    <p><?= rpos_t('rpos_vat_exempt_bulk_intro', (string) count($rows)) ?></p>
    <div class="rpos-vatx-scroll" tabindex="0" role="region" aria-label="<?= rpos_t('rpos_vat_exempt_bulk_title') ?>">
        <table class="rpos-vatx-table">
            <thead><tr><th scope="col"><?= rpos_t('rpos_vat_exempt_bulk_item') ?></th><th scope="col"><?= rpos_t('rpos_vat_exempt_matched') ?></th><th scope="col" class="rpos-vatx-num"><?= rpos_t('rpos_vat_exempt_bulk_price') ?></th><th scope="col" class="rpos-vatx-num"><?= rpos_t('rpos_vat_exempt_bulk_lower') ?></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $rpos_row) : $rpos_e = $rpos_row['match']['entries'][0]; ?>
                <tr>
                    <td><?= rpos_e((string) $rpos_row['item']['name']) ?></td>
                    <td><?= rpos_e($rpos_e[2] . ' · ' . $rpos_e[3]) ?> <span class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_entry_no', $rpos_e[0] . '.' . $rpos_e[1]) ?></span></td>
                    <td class="rpos-vatx-num"><?= rpos_e($rpos_money($rpos_row['prices']['price'])) ?></td>
                    <td class="rpos-vatx-num"><?= rpos_e($rpos_money($rpos_row['prices']['lower'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if ($skipped > 0) : ?>
    <p class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_bulk_skipped', (string) $skipped) ?></p>
    <?php endif; ?>
    <?php if ($all_count > count($rows)) : ?>
    <label class="rpos-vatx-choice rpos-vatx-all">
        <input type="checkbox" name="vat_exempt_all" value="1"<?= $all ? ' checked' : '' ?>>
        <span><?= rpos_t('rpos_vat_exempt_bulk_all', (string) $all_count) ?></span>
    </label>
    <?php endif; ?>

    <?php if ($rows !== [] || $all_count > 0) : ?>
    <fieldset class="rpos-vatx-choices">
        <legend class="rpos-vatx-legend"><?= rpos_t('rpos_vat_exempt_ask_title') ?></legend>
        <label class="rpos-vatx-choice">
            <input type="radio" name="vat_exempt_price" value="keep"<?= $choice === 'keep' ? ' checked' : '' ?>>
            <span><strong><?= rpos_t('rpos_vat_exempt_bulk_keep') ?></strong>
                <span class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_bulk_keep_note', $rpos_money($rpos_inside)) ?></span></span>
        </label>
        <label class="rpos-vatx-choice">
            <input type="radio" name="vat_exempt_price" value="lower"<?= $choice === 'lower' ? ' checked' : '' ?>>
            <span><strong><?= rpos_t('rpos_vat_exempt_bulk_lower_all') ?></strong>
                <span class="rpos-vatx-muted"><?= rpos_t('rpos_vat_exempt_bulk_lower_note', $rpos_money($rpos_inside)) ?></span></span>
        </label>
    </fieldset>
    <p class="rpos-vatx-hint"><?= $destination ? rpos_t('rpos_vat_exempt_does_category', $category) : rpos_t('rpos_vat_exempt_does_taxes') ?> <?= rpos_t('rpos_vat_exempt_hint') ?></p>
    <?php endif; ?>
</form>
</div>
