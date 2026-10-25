<?php
/*
 * "Inventory Count Details", the item's stock card (RadOSPOS views/items/form_count_details.php): the item, a stock
 * location and its quantity now, and every stock move there, newest first, as a timeline by day (#72): the time,
 * who made it (their card on hover, #73), in or out, and the remark; a sale's or a receiving's remark (POS n, RECV n)
 * links to its receipt with a preview, for the people who may open it.
 * $item, $locations, $location_id, $quantity_text, $days and $previews (Item_timeline), $can; $pager: the moves a page
 * at a time, under the timeline (#119: the lists' own bar, Table_list::pager)
 */
?>
<div id="count_details_wrap" data-rpos-dialog-default="close">
<form id="item_form" onsubmit="return false">
    <fieldset id="count_item_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8">
                <div class="input-group tw-input-group rf-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-barcode"></span></span>
                    <input type="text" name="item_number" value="<?= rpos_e((string) $item['item_number']) ?>" id="item_number" class="tw-input tw-input-sm" disabled placeholder=" ">
                    <label for="item_number" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 32px;"><?= rpos_t('items_item_number') ?></label>
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <input type="text" name="name" value="<?= rpos_e((string) $item['name']) ?>" id="name" class="tw-input tw-input-sm" disabled placeholder=" ">
                <label for="name" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_name') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8">
                <div class="input-group tw-input-group rf-group">
                    <span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-tag"></span></span>
                    <input type="text" name="category" value="<?= rpos_e((string) $item['category']) ?>" id="category" class="tw-input tw-input-sm" disabled placeholder=" ">
                    <label for="category" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 32px;"><?= rpos_t('items_category') ?></label>
                </div>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf rf-picker">
            <div class="tw-col-8 rf-host">
                <select name="stock_location" id="stock_location" class="tw-input"
                    hx-get="<?= rpos_e(rpos_url('items/count_details/' . (int) $item['item_id'])) ?>" hx-trigger="change" hx-target="#rpos-dialog-message" hx-swap="innerHTML" hx-indicator="#rpos-dialog">
                    <?php foreach ($locations as $id => $name) : ?>
                    <option value="<?= (int) $id ?>"<?= (int) $id === $location_id ? ' selected' : '' ?>><?= rpos_e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="stock_location" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_stock_location') ?></label>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-4 rf-host">
                <input type="text" name="quantity" value="<?= rpos_e($quantity_text[$location_id] ?? '0') ?>" id="quantity" class="tw-input tw-input-sm" disabled placeholder=" ">
                <label for="quantity" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?= rpos_t('items_current_quantity') ?></label>
            </div>
        </div>
    </fieldset>
</form>

<?php
require_once dirname(__DIR__, 2) . '/chat/lib/Chat_view.php';
$rpos_day = static function (string $ymd): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);

    return $d ? $d->format('l, F j, Y') : $ymd;
};
$rpos_time = static function (string $at): string {
    $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at);

    return $t ? $t->format(\Radiance\AppConfig::get('timeformat', 'h:i:s A') === 'H:i:s' ? 'H:i' : 'g:i A') : $at;
};
?>
<?php /* the moves as a timeline, newest first (owner, 2026-10-25: "make timeline and clickable links / previews", #72) */ ?>
<section id="rpos-stock-timeline" class="rpos-tl" aria-labelledby="rpos-tl-title">
    <h3 class="rpos-tl-title" id="rpos-tl-title"><?= rpos_t('items_inventory_data_tracking') ?></h3>
    <?php if ($days === []) : /* an empty table says so (owner, 2026-10-23) */ ?>
    <p class="rpos-tl-none"><?= rpos_t('radiance_no_records') ?></p>
    <?php endif; ?>
    <?php foreach ($days as $rpos_d) : ?>
    <div class="rpos-tl-day">
        <h4 class="rpos-tl-date"><?= rpos_e($rpos_day($rpos_d['day'])) ?></h4>
        <ol class="rpos-tl-moves">
            <?php foreach ($rpos_d['moves'] as $rpos_m) : ?>
            <?php
            $rpos_dir = $rpos_m['change'] > 0 ? 'is-in' : ($rpos_m['change'] < 0 ? 'is-out' : 'is-same');
            $rpos_qty = \Radiance\Money::format_quantity(abs($rpos_m['change']));
            $rpos_ref = $rpos_m['ref'];
            $rpos_pre = $rpos_ref !== null && !empty($can[$rpos_ref['kind']]) ? ($previews[$rpos_ref['kind']][$rpos_ref['id']] ?? null) : null;
            ?>
            <li class="rpos-tl-move <?= $rpos_dir ?>">
                <span class="rpos-tl-dot" aria-hidden="true"></span>
                <div class="rpos-tl-head">
                    <span class="rpos-tl-qty <?= $rpos_dir ?>"><?= $rpos_m['change'] > 0 ? '+' : ($rpos_m['change'] < 0 ? '−' : '') ?><?= rpos_e($rpos_qty) ?></span>
                    <?php if ($rpos_m['who'] !== '') : ?>
                    <span class="rpos-tl-who" data-rpos-person="<?= (int) $rpos_m['who_id'] ?>"><span class="rpos-nc-avatar" style="--rpos-hue: <?= Chat_view::hue($rpos_m['who_id']) ?>" aria-hidden="true"><?= rpos_e(Chat_view::initials($rpos_m['who'])) ?></span><?= rpos_e($rpos_m['who']) ?></span>
                    <?php endif; ?>
                    <time class="rpos-tl-time" datetime="<?= rpos_e(str_replace(' ', 'T', $rpos_m['at'])) ?>"><?= rpos_e($rpos_time($rpos_m['at'])) ?></time>
                </div>
                <?php if ($rpos_pre !== null) : ?>
                <?php
                $rpos_url = rpos_url(($rpos_ref['kind'] === 'sale' ? 'sales/receipt/' : 'receivings/receipt/') . $rpos_ref['id']);
                $rpos_sub = $rpos_ref['kind'] === 'sale'
                    ? implode(' · ', array_filter([$rpos_pre['who'], \Radiance\Money::format($rpos_pre['total'])]))
                    : $rpos_pre['supplier'];
                ?>
                <a class="rpos-chat-ref is-<?= rpos_e($rpos_ref['kind']) ?> rpos-tl-ref" href="<?= rpos_e($rpos_url) ?>" target="_blank" rel="noopener">
                    <span class="rpos-chat-ref-icon" aria-hidden="true"><?= $rpos_ref['kind'] === 'sale' ? 'POS' : 'RECV' ?></span>
                    <span class="rpos-chat-ref-text"><strong><?= rpos_e($rpos_m['remark']) ?></strong><?php if ($rpos_sub !== '') : ?><span><?= rpos_e($rpos_sub) ?></span><?php endif; ?></span>
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>
                </a>
                <?php elseif ($rpos_m['remark'] !== '') : ?>
                <p class="rpos-tl-remark"><?= rpos_e($rpos_m['remark']) ?></p>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ol>
    </div>
    <?php endforeach; ?>
    <div class="rpos-tl-pager bootstrap-table bootstrap3"><?= $pager ?? '' ?></div>
</section>
</div>
