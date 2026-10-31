<?php
/*
 * One category on Items > Categories (#99, Item_coverage::categories()): its name (a "review" badge when its name does
 * not look like medicine and no one has looked at it yet), its items, a switch per special-discount code that saves at
 * once (HTMX: this row comes back), and Cover all / Cover none. On a phone the row is a card (rpos-coverage.css).
 * Reads $row.
 */
use Radiance\Pos\Coverage;

$rpos_L = static fn (string $key, string ...$args): string => \Radiance\Lang::line($key, ...$args);
$rpos_name = $row['category'] !== '' ? $row['category'] : $rpos_L('rpos_items_cover_no_category');
$rpos_codes = ['SC' => 'rpos_items_cover_code_sc', 'PWD' => 'rpos_items_cover_code_pwd', 'NAAC' => 'rpos_items_cover_code_naac', 'SP' => 'rpos_items_cover_code_sp'];
$rpos_post = static fn (array $vals): string => ' hx-post="' . rpos_e(rpos_url('items/save_category')) . '" hx-vals="' . rpos_e((string) json_encode(['category' => $row['category']] + $vals)) . '"'
    . ' hx-target="closest tr" hx-swap="outerHTML" hx-sync="closest tbody:queue all"';
// Cover all stays offered on a category no one has saved yet: pressing it keeps it covered and marks it reviewed
$rpos_all = $row['saved'] && !in_array(false, $row['marks'], true);
$rpos_none = !in_array(true, $row['marks'], true);
?>
<tr class="rpos-cover-row<?= $row['review'] !== [] ? ' is-review' : '' ?>" id="rpos-cover-<?= substr(md5(mb_strtolower($row['category'])), 0, 12) ?>" data-rpos-cover-name="<?= rpos_e(mb_strtolower($rpos_name)) ?>">
    <th scope="row" class="rpos-cover-name">
        <span class="rpos-cover-title"><?= rpos_e($rpos_name) ?></span>
        <?php if ($row['review'] !== []) : ?>
        <span class="rpos-cover-badge" title="<?= rpos_e($rpos_L('rpos_items_cover_review_why', implode(', ', $row['review']))) ?>"><span class="glyphicon glyphicon-warning-sign" aria-hidden="true"></span> <?= rpos_e($rpos_L('rpos_items_cover_review')) ?></span>
        <?php endif; ?>
        <?php if ($row['own'] > 0) : ?>
        <span class="rpos-cover-own"><?= rpos_e($rpos_L('rpos_items_cover_own', number_format($row['own']))) ?></span>
        <?php endif; ?>
    </th>
    <td class="rpos-cover-items" data-label="<?= rpos_e($rpos_L('rpos_items_cover_items')) ?>"><?= rpos_e(number_format($row['items'])) ?></td>
    <?php foreach (Coverage::CODES as $rpos_code) : ?>
    <?php $rpos_on = $row['marks'][$rpos_code]; ?>
    <td class="rpos-cover-code" data-label="<?= rpos_e($rpos_L($rpos_codes[$rpos_code])) ?>">
        <button type="button" class="rpos-cover-switch<?= $rpos_on ? ' is-on' : '' ?>" role="switch" aria-checked="<?= $rpos_on ? 'true' : 'false' ?>" data-rpos-cover-code="<?= $rpos_code ?>"
            aria-label="<?= rpos_e($rpos_L($rpos_on ? 'rpos_items_cover_on' : 'rpos_items_cover_off', $rpos_L($rpos_codes[$rpos_code]), $rpos_name)) ?>"
            title="<?= rpos_e($rpos_L($rpos_on ? 'rpos_items_cover_on' : 'rpos_items_cover_off', $rpos_L($rpos_codes[$rpos_code]), $rpos_name)) ?>"<?= $rpos_post(['code' => $rpos_code, 'covered' => $rpos_on ? '0' : '1']) ?>>
            <span class="rpos-cover-track" aria-hidden="true"><span class="rpos-cover-knob"></span></span>
            <span class="rpos-cover-state"><?= rpos_e($rpos_L($rpos_on ? 'rpos_items_cover_yes' : 'rpos_items_cover_no')) ?></span>
        </button>
    </td>
    <?php endforeach; ?>
    <td class="rpos-cover-actions">
        <button type="button" class="tw-btn tw-btn-sm tw-btn-default"<?= $rpos_all ? ' disabled' : '' ?><?= $rpos_post(['all' => '1']) ?>><?= rpos_icon('ok') ?><?= rpos_e($rpos_L('rpos_items_cover_all')) ?></button>
        <button type="button" class="tw-btn tw-btn-sm tw-btn-default"<?= $rpos_none ? ' disabled' : '' ?><?= $rpos_post(['all' => '0']) ?>><?= rpos_icon('remove') ?><?= rpos_e($rpos_L('rpos_items_cover_none')) ?></button>
    </td>
</tr>
