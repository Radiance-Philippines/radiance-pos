<?php
/*
 * Start from Low stock's lines (Orders::suggest_data), inside the Create orders form: how many items from how many
 * suppliers, then one group per supplier (or the one chosen) with each line ticked: the item, what sold in the window,
 * in stock, on order, its reorder level, the quantity to order (packs of the item's pack size when it has one; it can
 * be changed) with its cost, and why in plain words. Items without a supplier come last, with a supplier to order them
 * from. On a phone each line is a card (public/css/rpos-orders.css).
 * @var array{location: int, window: int, lead: int, cover: int, supplier: int} $settings
 * @var list<array{supplier_id: int, name: string, lines: list<array>, total: string}> $groups
 */
use Radiance\Lang;

// every supplier's, not only the page's (Orders::suggest_data); the lines a page at a time (#119): $pager under them
$supplier_count ??= count(array_filter($groups, static fn (array $g): bool => $g['supplier_id'] > 0));
?>
<?php if ($groups === []) : ?>
    <div class="rpos-suggest-empty">
        <span class="glyphicon glyphicon-ok-sign" aria-hidden="true"></span>
        <p><?php echo rpos_e(Lang::line('rpos_orders_nothing_to_order', (string) $settings['lead'], (string) $settings['cover'], (string) $settings['window'])); ?></p>
    </div>
<?php else : ?>
    <p class="rpos-suggest-summary" role="status"><?php echo rpos_e(Lang::line($supplier_count === 1 ? 'rpos_orders_summary_one' : 'rpos_orders_summary', (string) $count, (string) $supplier_count)); ?></p>

    <?php foreach ($groups as $g => $group) : ?>
        <section class="rpos-suggest-group" aria-labelledby="rpos-suggest-group-<?php echo $g; ?>">
            <header class="rpos-suggest-group-head">
                <label class="rpos-suggest-all"><input type="checkbox" class="tw-checkbox" data-rpos-check-group checked aria-label="<?php echo rpos_t('rpos_orders_tick_all'); ?>"></label>
                <h2 id="rpos-suggest-group-<?php echo $g; ?>"><?php echo rpos_e($group['supplier_id'] > 0 ? $group['name'] : Lang::line('rpos_orders_no_supplier')); ?></h2>
                <span class="rpos-suggest-meta"><?php echo rpos_e(Order_mail::items_text(count($group['lines'])) . ($group['total'] !== '' ? ' · ' . $group['total'] : '')); ?></span>
                <?php if ($group['supplier_id'] === 0) : ?>
                    <label class="rpos-suggest-none"><span><?php echo rpos_t('rpos_orders_order_these_from'); ?></span>
                        <?php echo \Radiance\Picker::select('none_supplier', '', ['' => Lang::line('rpos_orders_choose_supplier')] + array_map('strval', $suppliers), ['id' => 'rpos-suggest-none-supplier', 'width' => 'auto']); ?></label>
                <?php endif; ?>
            </header>
            <div class="rpos-suggest-scroll">
            <table class="rpos-suggest-table">
                <thead>
                    <tr>
                        <th class="rpos-suggest-tick"><span class="sr-only"><?php echo rpos_t('rpos_orders_tick_all'); ?></span></th>
                        <th><?php echo rpos_t('items_item'); ?></th>
                        <th class="rpos-suggest-num"><?php echo rpos_e(Lang::line('rpos_orders_sold_days', (string) $settings['window'])); ?></th>
                        <th class="rpos-suggest-num"><?php echo rpos_t('rpos_orders_in_stock'); ?></th>
                        <th class="rpos-suggest-num"><?php echo rpos_t('rpos_orders_on_order'); ?></th>
                        <th class="rpos-suggest-num"><?php echo rpos_t('rpos_orders_reorder_level'); ?></th>
                        <th class="rpos-suggest-qty"><?php echo rpos_t('rpos_orders_to_order'); ?></th>
                        <?php if ($show_prices) : ?><th class="rpos-suggest-num"><?php echo rpos_t('receivings_cost'); ?></th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($group['lines'] as $line) : ?>
                        <tr class="rpos-suggest-line<?php echo $line['ticked'] ? '' : ' rpos-suggest-off'; ?>">
                            <td class="rpos-suggest-tick"><input type="checkbox" class="tw-checkbox" name="pick[]" value="<?php echo (int) $line['item_id']; ?>"<?php echo $line['ticked'] ? ' checked' : ''; ?> aria-label="<?php echo rpos_e(Lang::line('rpos_orders_tick', $line['name'])); ?>"></td>
                            <td class="rpos-suggest-item">
                                <div class="rpos-suggest-name"><?php echo rpos_e($line['name']); ?></div>
                                <div class="rpos-suggest-sub">
                                    <?php if ($line['number'] !== '') : ?><span><?php echo rpos_e($line['number']); ?></span><?php endif; ?>
                                    <?php if ($settings['supplier'] > 0 && $line['own_supplier'] !== '' && $line['own_supplier'] !== $group['name']) : ?><span><?php echo rpos_e(Lang::line('rpos_orders_usually_from', $line['own_supplier'])); ?></span><?php endif; ?>
                                </div>
                                <div class="rpos-suggest-why"><?php echo rpos_e($line['reason']); ?></div>
                            </td>
                            <td class="rpos-suggest-num" data-label="<?php echo rpos_e(Lang::line('rpos_orders_sold_days', (string) $settings['window'])); ?>"><?php echo rpos_e($line['sold']); ?></td>
                            <td class="rpos-suggest-num" data-label="<?php echo rpos_t('rpos_orders_in_stock'); ?>"><?php echo rpos_e($line['stock']); ?></td>
                            <td class="rpos-suggest-num" data-label="<?php echo rpos_t('rpos_orders_on_order'); ?>"><?php echo rpos_e($line['on_order']); ?></td>
                            <td class="rpos-suggest-num" data-label="<?php echo rpos_t('rpos_orders_reorder_level'); ?>"><?php echo rpos_e($line['reorder']); ?></td>
                            <td class="rpos-suggest-qty" data-label="<?php echo rpos_t('rpos_orders_to_order'); ?>">
                                <span class="rpos-suggest-qty-box">
                                    <input type="text" name="packs[<?php echo (int) $line['item_id']; ?>]" value="<?php echo rpos_e($line['packs']); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off"
                                           aria-label="<?php echo rpos_e(Lang::line('rpos_orders_to_order') . ': ' . $line['name']); ?>">
                                    <?php if ($line['pack'] !== '') : ?><span class="rpos-suggest-pack"><?php echo rpos_e(Lang::line('rpos_orders_times_pack', $line['pack'])); ?></span><?php endif; ?>
                                </span>
                            </td>
                            <?php if ($show_prices) : ?><td class="rpos-suggest-num" data-label="<?php echo rpos_t('receivings_cost'); ?>"><?php echo rpos_e($line['cost']); ?></td><?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </section>
    <?php endforeach; ?>

    <div class="rpos-suggest-pager bootstrap-table bootstrap3"><?php echo $pager ?? ''; ?></div>
    <?php /* the ticks of every page, kept for this tab (#119, public/js/rpos-orders.js): every line as suggested
             [item, ticked, packs], the settings they belong to, the count and Clear; Create posts them in "ticked" */ ?>
    <script type="application/json" id="rpos-suggest-lines" data-key="<?php echo rpos_e((string) ($ticks_key ?? '')); ?>"><?php echo json_encode($all_lines ?? [], JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
    <input type="hidden" name="ticked" value="" data-rpos-suggest-ticked-field>
    <?php if (($pages ?? 1) > 1) : ?>
    <p class="rpos-suggest-ticks" data-rpos-suggest-ticks role="status" aria-live="polite">
        <span data-rpos-suggest-ticks-text data-template="<?php echo rpos_e(Lang::line('rpos_orders_ticked_pages', '{n}')); ?>"></span>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" data-rpos-suggest-clear><span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t('rpos_orders_clear_ticks'); ?></button>
    </p>
    <?php endif; ?>

    <div class="rpos-suggest-bar">
        <span class="rpos-suggest-bar-text"><?php echo rpos_t('rpos_orders_create_hint'); ?></span>
        <button type="submit" class="tw-btn tw-btn-success" id="rpos-suggest-submit"><span class="glyphicon glyphicon-ok">&nbsp;</span><?php echo rpos_t($settings['supplier'] > 0 || $supplier_count <= 1 ? 'rpos_orders_create_one' : 'rpos_orders_create'); ?></button>
    </div>
<?php endif; ?>
