<?php
/*
 * The note above the routing list: how many categories have no station and where they go (the default station, or
 * nowhere). Redrawn out of band after a change ($oob).
 * $unrouted_count, $default_station, $stations
 */
$rpos_default_name = '';
foreach ($stations ?? [] as $rpos_s) {
    if ((int) $rpos_s['station_id'] === (int) ($default_station ?? 0) && (int) $rpos_s['deleted'] === 0) {
        $rpos_default_name = (string) $rpos_s['name'];
    }
}
?>
<p id="rpos-kitchen-unrouted" class="rpos-kitchen-unrouted<?php echo (int) $unrouted_count > 0 ? ' has-some' : ''; ?>" role="status"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php if ((int) $unrouted_count > 0) : ?>
        <?php echo rpos_icon($rpos_default_name !== '' ? 'star' : 'eye-off'); ?><span><?php echo rpos_t('rpos_kitchen_unrouted_note', (string) (int) $unrouted_count); ?>
        <?php echo $rpos_default_name !== '' ? rpos_t('rpos_kitchen_goes_default', $rpos_default_name) : rpos_t('rpos_kitchen_goes_nowhere'); ?></span>
    <?php endif; ?>
</p>
