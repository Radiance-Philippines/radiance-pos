<?php
/*
 * The Tiles view's panel (#188), inside views/register.php: drawn with every register, but the page keeps the first
 * one (hx-preserve: the tab, the search and the tiles stay as the cashier left them while the sale redraws). Its host
 * carries the register's branch: public/js/rpos-tiles.js loads the tiles again when the branch changes, and fills
 * .rpos-tiles-content from sales/tiles (views/tiles.php). Until then a skeleton of tiles; the <template>s are what the
 * script shows when the items can't come (an error with Try again, offline, signed out).
 * @var int $location
 */
$rpos_state = static function (string $state, string $icon, string $title, string $text, string $button = ''): string {
    return '<template data-rpos-tiles-state="' . $state . '"><div class="rpos-tiles-state rpos-tiles-state-' . $state . '" role="alert">'
        . '<span class="rpos-tiles-state-icon" aria-hidden="true"><span class="glyphicon glyphicon-' . $icon . '"></span></span>'
        . '<p class="rpos-tiles-state-title">' . rpos_t($title) . '</p><p class="rpos-tiles-state-text">' . rpos_t($text) . '</p>' . $button . '</div></template>';
};
$rpos_retry = '<button type="button" class="tw-btn tw-btn-sm tw-btn-primary rpos-tiles-state-btn" data-rpos-tiles-retry>' . rpos_icon('rotate-cw') . rpos_t('rpos_sales_tiles_retry') . '</button>';
$rpos_signin = '<a class="tw-btn tw-btn-sm tw-btn-primary rpos-tiles-state-btn" href="' . rpos_e(rpos_url('login')) . '">' . rpos_icon('log-in') . rpos_t('rpos_sales_tiles_signin') . '</a>';
$rpos_ghosts = static function (int $n): string {
    $html = '';
    for ($i = 0; $i < $n; $i++) {
        $html .= '<span class="rpos-tile-ghost"><span class="rpos-skeleton-box"></span><span class="rpos-skeleton-bar"></span><span class="rpos-skeleton-bar rpos-tile-ghost-short"></span></span>';
    }

    return '<div class="rpos-tiles rpos-tiles-skeleton" aria-hidden="true">' . $html . '</div>';
};
?>
<div class="rpos-tiles-host" data-rpos-location="<?php echo (int) $location; ?>">
    <section id="rpos-tiles" class="rpos-tiles-panel tw-card" hx-preserve="true" aria-label="<?php echo rpos_t('rpos_sales_tiles_label'); ?>" aria-busy="true"
             data-rpos-tiles-url="<?php echo rpos_e(rpos_url('sales/tiles')); ?>" data-rpos-location="<?php echo (int) $location; ?>">
        <div class="rpos-tiles-content">
            <div class="rpos-tiles-head" aria-hidden="true">
                <div class="rpos-tiles-tabs rpos-tiles-tabs-ghost"><span class="rpos-skeleton-bar"></span><span class="rpos-skeleton-bar"></span><span class="rpos-skeleton-bar"></span><span class="rpos-skeleton-bar"></span></div>
            </div>
            <div class="rpos-tiles-body"><?php echo $rpos_ghosts(12); ?></div>
        </div>
        <template data-rpos-tiles-state="loading"><?php echo $rpos_ghosts(12); ?></template>
        <?php echo $rpos_state('error', 'circle-alert', 'rpos_sales_tiles_error_title', 'rpos_sales_tiles_error', $rpos_retry); ?>
        <?php echo $rpos_state('offline', 'wifi-off', 'rpos_sales_tiles_offline_title', 'rpos_sales_tiles_offline', $rpos_retry); ?>
        <?php echo $rpos_state('session', 'lock', 'rpos_sales_tiles_session_title', 'rpos_sales_tiles_session', $rpos_signin); ?>
    </section>
</div>
