<?php
/*
 * Home (owner, 2026-10-24: "the menu and home page is redundant ... Remittance?? announcement? Radiance news???" ->
 * "ok i want that"): "Today", the person's own sales today, their notices, low stock and what expires soon (with the
 * Low Inventory report's grant), and Radiance's news. Each panel loads by itself (Home::panel) behind a skeleton, so
 * the page shows at once. The module tiles (RadOSPOS views/home/home.php: icon + name, the description as tooltip)
 * stay for phones only, where the menu hides behind ☰; on a wider screen the menu bar already has them.
 * $modules (Grants::menu), $panels (Home::panels)
 */
$rpos_titles = [
    'today' => rpos_t('rpos_home_my_sales'),
    'notices' => rpos_t('rpos_home_notices'),
    'low_stock' => rpos_t('rpos_home_low_stock'),
    'expiring' => rpos_t('rpos_home_expiring'),
    'news' => rpos_t('radiance_news_heading'),
];
?>
<div class="rpos-home">
<div id="home_module_list" class="rpos-home-tiles phone:tw-grid phone:tw-grid-cols-4 phone:tw-gap-x-1 phone:tw-gap-y-3.5 phone:tw-px-0 phone:tw-py-4">
    <?php foreach ($modules as $module) : ?>
        <?php $id = $module['module_id']; ?>
        <div class="home-module tw-m-1 tw-inline-block tw-min-w-[7em] tw-p-3 tw-text-center phone:tw-m-0 phone:tw-min-w-0 phone:tw-p-1.5" title="<?php echo rpos_t('module_' . $id . '_desc'); ?>">
            <a class="tw-block" href="<?php echo rpos_url($id); ?>">
                <img class="phone:tw-h-auto phone:tw-max-w-full" src="<?php echo rpos_module_icon($id); ?>" alt="<?php echo rpos_t('module_' . $id); ?>" width="64" height="64" decoding="async" data-rpos-skeleton />
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url($id); ?>"><?php echo rpos_t('module_' . $id); ?></a>
        </div>
    <?php endforeach; ?>
</div>

<div class="rpos-home-today" aria-label="<?php echo rpos_t('rpos_home_today'); ?>">
    <?php foreach ($panels as $rpos_panel) : ?>
    <section class="rpos-home-panel rpos-home-panel-<?php echo $rpos_panel; ?>" hx-get="<?php echo rpos_e(rpos_url('home/panel/' . $rpos_panel)); ?>" hx-trigger="load" hx-swap="innerHTML" aria-busy="true">
        <h2 class="rpos-home-panel-title"><?php echo $rpos_titles[$rpos_panel]; ?></h2>
        <div class="rpos-home-panel-skeleton" aria-hidden="true">
            <span class="rpos-skeleton-bar" style="width: 46%"></span>
            <span class="rpos-skeleton-bar" style="width: 82%"></span>
            <span class="rpos-skeleton-bar" style="width: 64%"></span>
        </div>
    </section>
    <?php endforeach; ?>
</div>
</div>
