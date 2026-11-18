<?php
/*
 * Settings > Kitchen (#392, docs/KITCHEN.md 4.1; T9): the stations (kitchen_stations.php), then where each item category goes
 * (the routing list, modules/table, paginated, with a search and the "no station" filter). A tab only while the admin's
 * `kitchen` feature is on; the stations and the routing save as they are changed (HTMX), no Save button.
 * $stations, $default_station, $can_kitchen, $unrouted_count (kitchen_stations_data), $routes_html (the list)
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-ewallet.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-kitchen.css')); ?>">
<section id="rpos-kitchen" class="rpos-time-clock rpos-kitchen" aria-labelledby="rpos-kitchen-title">
    <header class="rpos-time-clock-head">
        <?php echo rpos_module_icon('kitchen', ''); ?>
        <div>
            <h3 id="rpos-kitchen-title"><?php echo rpos_t('rpos_kitchen_set_title'); ?></h3>
            <p><?php echo rpos_t('rpos_kitchen_set_lead'); ?></p>
        </div>
    </header>
    <?php if (empty($can_kitchen)) : ?>
    <p class="rpos-note" role="note"><?php echo rpos_t('rpos_kitchen_view_only'); ?></p>
    <?php endif; ?>
    <p class="rpos-time-clock-who"><?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_kitchen_set_who'); ?></span></p>

    <?php $oob = false; require __DIR__ . '/kitchen_stations.php'; ?>

    <div class="rpos-kitchen-routes" id="rpos-kitchen-routes">
        <h4 class="rpos-ew-wallets-title"><?php echo rpos_icon('list-checks'); ?><?php echo rpos_t('rpos_kitchen_routes_title'); ?></h4>
        <p class="rpos-ew-fees-lead"><?php echo rpos_t('rpos_kitchen_routes_lead'); ?></p>
        <?php $oob = false; require __DIR__ . '/kitchen_unrouted.php'; ?>
        <div id="table_holder" class="rpos-office-list">
            <?php echo $routes_html; ?>
        </div>
    </div>
</section>
