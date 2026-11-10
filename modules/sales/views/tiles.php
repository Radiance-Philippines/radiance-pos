<?php
/*
 * The Tiles view's items (#188), answered by sales/tiles into views/tiles_panel.php's .rpos-tiles-content (page 1: the
 * tabs or the search's line, the tiles, Show more) or added under the tiles (a later page: its tiles and the next Show
 * more). A tile is a button carrying the value the search would pick (an item id, "KIT 3"); ts/rpos-tiles.ts
 * sends it to sales/add through the scan queue (ts/rpos-scan.ts), so a tap adds exactly what picking it does.
 * The states: no item in the shop yet (Add an item for whoever may, else who to ask), nothing found (Clear search),
 * an empty tab.
 * @var bool $page_only  a later page: only its tiles and the next Show more
 * @var array{tiles: list<array<string, mixed>>, total: int, more: bool} $result
 * @var string $tab best | all | kits | cat
 * @var string $category the category of cat
 * @var string $q the text typed ('' none)
 * @var list<string> $categories
 * @var bool $has_best, $has_kits, $has_items, $can_new_item
 * @var int $best_days, $page, $location
 */
$rpos_tile = static function (array $t): string {
    if ($t['kind'] === 'kit') {
        $parts = \Radiance\Lang::line($t['parts'] === 1 ? 'rpos_sales_tiles_kit_one' : 'rpos_sales_tiles_kit_parts', (string) $t['parts']);
        $meta = '<span class="rpos-tile-kit">' . rpos_icon('package') . rpos_e($parts) . '</span>';
        $media = '<span class="rpos-tile-media rpos-hue-' . Sales_tiles::hue($t['name']) . '" aria-hidden="true"><span class="glyphicon glyphicon-package rpos-tile-glyph"></span></span>';
        $label = \Radiance\Lang::line('rpos_sales_tiles_add', $t['name']) . ', ' . $parts;
        $class = 'rpos-tile is-kit';
    } else {
        $stock = '';
        $out = false;
        if ($t['stock_num'] !== null) {
            $out = !$t['stock_num']->gt(\Radiance\Pos\Num::zero());
            $stock = $out ? \Radiance\Lang::line('rpos_sales_tiles_out') : \Radiance\Lang::line('rpos_sales_tiles_in_stock', (string) $t['stock_text']);
        }
        $media = $t['pic_url'] !== ''
            ? '<span class="rpos-tile-media is-photo" aria-hidden="true"><img src="' . rpos_e($t['pic_url']) . '" alt="" width="240" height="240" loading="lazy" decoding="async" data-rpos-skeleton="box"></span>'
            : '<span class="rpos-tile-media rpos-hue-' . Sales_tiles::hue($t['name']) . '" aria-hidden="true"><span class="rpos-tile-letter">' . rpos_e(Sales_tiles::letter($t['name'])) . '</span></span>';
        $meta = '<span class="rpos-tile-price">' . rpos_e($t['price_text']) . '</span>'
            . ($stock !== '' ? '<span class="rpos-tile-stock' . ($out ? ' is-out' : '') . '">' . rpos_e($stock) . '</span>' : '');
        $label = \Radiance\Lang::line('rpos_sales_tiles_add', $t['name']) . ', ' . $t['price_text'] . ($stock !== '' ? ', ' . $stock : '');
        $class = 'rpos-tile' . ($out ? ' is-out' : '');
    }

    return '<button type="button" class="' . $class . '" data-rpos-tile="' . rpos_e($t['value']) . '"' . ($t['item_id'] > 0 ? ' data-item-id="' . (int) $t['item_id'] . '"' : '')
        . ' aria-label="' . rpos_e($label) . '" title="' . rpos_e($t['name'] . ($t['item_number'] !== '' ? ' · ' . $t['item_number'] : '')) . '">'
        . $media
        . '<span class="rpos-tile-count" aria-hidden="true" hidden></span>'
        . '<span class="rpos-tile-name">' . rpos_e($t['name']) . '</span>'
        . '<span class="rpos-tile-meta">' . $meta . '</span>'
        . '</button>';
};
$rpos_left = max(0, $result['total'] - (($page - 1) * Sales_tiles::PAGE + count($result['tiles'])));
$rpos_foot = '<div class="rpos-tiles-foot">'
    . ($result['more'] ? '<button type="button" class="tw-btn rpos-tiles-more" data-rpos-tiles-more="' . ($page + 1) . '">' . rpos_icon('chevron-down') . rpos_t('rpos_sales_tiles_more', number_format($rpos_left)) . '</button>' : '')
    . '</div>';
$rpos_tiles_html = implode('', array_map($rpos_tile, $result['tiles']));
?>
<?php if ($page_only) : ?>
<div data-rpos-tiles-page="<?php echo (int) $page; ?>"><?php echo $rpos_tiles_html; ?></div>
<?php echo $rpos_foot; ?>
<?php return; endif; ?>
<?php
$rpos_tab = static function (string $value, string $label, ?string $icon, bool $active): string {
    return '<button type="button" role="tab" class="rpos-tiles-tab' . ($active ? ' is-active' : '') . '" aria-selected="' . ($active ? 'true' : 'false') . '"'
        . ' tabindex="' . ($active ? '0' : '-1') . '" data-rpos-tab="' . rpos_e($value) . '">'
        . ($icon !== null ? rpos_icon($icon) : '') . '<span>' . rpos_e($label) . '</span></button>';
};
$rpos_active = $tab === 'cat' ? 'cat:' . $category : $tab;
?>
<div class="rpos-tiles-head" id="rpos-tiles-head">
    <?php if ($q !== '' && $result['total'] > 0) : ?>
        <div class="rpos-tiles-found" role="status">
            <span class="rpos-tiles-found-text"><?php echo rpos_icon('search'); ?><?php echo rpos_t('rpos_sales_tiles_found', number_format($result['total']), $q); ?></span>
            <button type="button" class="tw-btn tw-btn-sm rpos-tiles-clear" data-rpos-tiles-clear><?php echo rpos_icon('x'); ?><?php echo rpos_t('rpos_sales_tiles_clear'); ?></button>
        </div>
    <?php elseif ($has_items && $q === '') : ?>
        <div class="rpos-tiles-tabs" role="tablist" aria-label="<?php echo rpos_t('rpos_sales_tiles_categories'); ?>">
            <?php
            if ($has_best) {
                echo $rpos_tab('best', \Radiance\Lang::line('rpos_sales_tiles_best'), 'star', $rpos_active === 'best');
            }
            echo $rpos_tab('all', \Radiance\Lang::line('rpos_sales_tiles_all'), 'layout-grid', $rpos_active === 'all');
            foreach ($categories as $rpos_category) {
                echo $rpos_tab('cat:' . $rpos_category, $rpos_category, 'tag', $rpos_active === 'cat:' . $rpos_category);
            }
            if ($has_kits) {
                echo $rpos_tab('kits', \Radiance\Lang::line('rpos_sales_tiles_kits'), 'package', $rpos_active === 'kits');
            }
            ?>
        </div>
        <?php if ($tab === 'best' && $best_days > 0) : ?>
            <p class="rpos-tiles-note"><?php echo rpos_t('rpos_sales_tiles_best_note', (string) $best_days); ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>
<div class="rpos-tiles-body" data-rpos-tab="<?php echo rpos_e($rpos_active); ?>" data-rpos-q="<?php echo rpos_e($q); ?>" data-rpos-total="<?php echo (int) $result['total']; ?>">
    <?php if (!$has_items) : ?>
        <div class="rpos-tiles-state rpos-tiles-state-empty" role="status">
            <span class="rpos-tiles-state-icon" aria-hidden="true"><span class="glyphicon glyphicon-package-plus"></span></span>
            <p class="rpos-tiles-state-title"><?php echo rpos_t('rpos_sales_tiles_none_title'); ?></p>
            <?php // Return mode (#299): nothing to return in a shop with no items, and no hint to add one (an item just made was
            // never sold, owner 2026-11-09). The panel is kept as the register redraws, so the register's data-rpos-mode
            // picks the words (public/css/rpos-tiles.css), as it hides Add item ?>
            <p class="rpos-tiles-state-text" data-rpos-tiles-return-only><?php echo rpos_t('rpos_sales_tiles_none_return'); ?></p>
            <?php if ($can_new_item) : ?>
                <p class="rpos-tiles-state-text" data-rpos-tiles-sale-only><?php echo rpos_t('rpos_sales_tiles_none'); ?></p>
                <button type="button" class="tw-btn tw-btn-sm tw-btn-primary rpos-tiles-state-btn" data-rpos-tiles-new-item><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_sales_tiles_add_item'); ?></button>
            <?php else : ?>
                <p class="rpos-tiles-state-text" data-rpos-tiles-sale-only><?php echo rpos_t('rpos_sales_tiles_none_ask'); ?></p>
            <?php endif; ?>
        </div>
    <?php elseif ($result['tiles'] === [] && $q !== '') : ?>
        <div class="rpos-tiles-state rpos-tiles-state-nomatch" role="status">
            <span class="rpos-tiles-state-icon" aria-hidden="true"><span class="glyphicon glyphicon-search"></span></span>
            <p class="rpos-tiles-state-title"><?php echo rpos_t('rpos_sales_tiles_no_match_title', $q); ?></p>
            <p class="rpos-tiles-state-text"><?php echo rpos_t('rpos_sales_tiles_no_match'); ?></p>
            <button type="button" class="tw-btn tw-btn-sm rpos-tiles-state-btn" data-rpos-tiles-clear><?php echo rpos_icon('x'); ?><?php echo rpos_t('rpos_sales_tiles_clear'); ?></button>
        </div>
    <?php elseif ($result['tiles'] === []) : ?>
        <div class="rpos-tiles-state rpos-tiles-state-tab" role="status">
            <span class="rpos-tiles-state-icon" aria-hidden="true"><span class="glyphicon glyphicon-inbox"></span></span>
            <p class="rpos-tiles-state-title"><?php echo rpos_t('rpos_sales_tiles_empty_tab_title'); ?></p>
            <p class="rpos-tiles-state-text"><?php echo rpos_t('rpos_sales_tiles_empty_tab'); ?></p>
            <button type="button" class="tw-btn tw-btn-sm rpos-tiles-state-btn" data-rpos-tab-go="all"><?php echo rpos_icon('layout-grid'); ?><?php echo rpos_t('rpos_sales_tiles_all'); ?></button>
        </div>
    <?php else : ?>
        <div class="rpos-tiles" id="rpos-tiles-grid" role="group" aria-label="<?php echo rpos_t('rpos_sales_tiles_label'); ?>"><?php echo $rpos_tiles_html; ?></div>
    <?php endif; ?>
</div>
<?php echo $rpos_foot; ?>
