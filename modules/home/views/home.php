<?php
/*
 * Home (owner, 2026-10-24: "the menu and home page is redundant ... Remittance?? announcement? Radiance news???" ->
 * "ok i want that", then "add some charts. and maximize width." and "make sure that this dashboard is permission
 * aware."): "Today", across the whole width: the person's own sales today, the shop's sales of the last 7 days and the
 * best sellers (charts), their notices, low stock and what expires soon, and Radiance's news; a person who sees only
 * their own sales (#96) has their own last 7 days in place of the shop's, and no best sellers; each panel only with
 * the grant of the screen it summarises (Home::panels). Each panel loads by itself (Home::panel) behind a skeleton, so
 * the page shows at once. The module tiles (icon + name, the description as tooltip)
 * stay for phones only, where the menu hides behind ☰; on a wider screen the menu bar already has them.
 * The panels are a bento ("Pls bentofy"): tiles of one or two cells that meet edge to edge, placed per screen size by
 * Home_dashboard::bento for exactly this person's panels (four columns from 1200px, two on a tablet and on a phone).
 * The dashboard comes first (#179; owner, 2026-10-31: "pasikip na ng pasikip ang dashboard", "mag hire ka ng malupet na
 * UI/UX designer para dito"): the person's figures, the week's wave and the notices, then one "For you" band, then the
 * rest of the panels. The band (Home_dashboard::with_rail: under the first band, at a row no tile reaches across) holds
 * small cards side by side: Sinag's setup list (#158: how many things are left, opened in place), the free training's
 * offer (#104) and Refer & earn (#171), each of the two with "Hide for now" (Home_cards: 30 days, this person), and
 * Home's tutorials (#103), which on every other page are the strip under the top bar. Nothing stands above the
 * dashboard but the top bar, the menu and the bars a shop must see (the demo's, Radiance support's, a balance due).
 * $modules (Grants::menu), $panels (Home::panels), $bento (wide / tablet / phone: Home_dashboard::bento, moved for the
 * band), $rail (wide / tablet / phone: the band's row; null: no band), $checklist (may see the setup list), $training
 * (Training::offer, null when hidden), $refer (Refer::offer and not hidden), $tutorials (Home's tutorials' ids)
 */
$rpos_titles = [
    'today' => rpos_t('rpos_home_my_sales'),
    'shop_today' => rpos_t('rpos_home_shop_today'),
    'sales_week' => rpos_t('rpos_home_sales_week'),
    'my_week' => rpos_t('rpos_home_my_week'),
    'notices' => rpos_t('rpos_home_notices'),
    'low_stock' => rpos_t('rpos_home_low_stock'),
    'expiring' => rpos_t('rpos_home_expiring'),
    'top_items' => rpos_t('rpos_home_top_items'),
    'operations' => rpos_t('rpos_home_operations'),
    'news' => rpos_t('radiance_news_heading'),
];
?>
<div class="rpos-home">
<?php
// the free plan's notice (core/Plan, owner 2026-12-07): one slim line for the shop's admin, what is used of each limit and the way to the full plan
$plan ??= [];
if ($plan !== []) :
    $rpos_used = [];
    foreach ($plan as $rpos_limit) {
        $rpos_used[] = rpos_e(\Radiance\Lang::line('rpos_plan_notice_' . $rpos_limit['limit'])) . ' ' . rpos_e(\Radiance\Lang::line('rpos_plan_notice_of', (string) $rpos_limit['used'], (string) $rpos_limit['max']));
    }
?>
<p class="rpos-home-plan" id="rpos-home-plan" role="note"><strong><?php echo rpos_t('rpos_plan_notice_title'); ?></strong> <span><?php echo implode(' &middot; ', $rpos_used); ?></span>
    <a class="tw-btn tw-btn-default tw-btn-xs" href="mailto:hello@radianceph.com?subject=Full%20plan"><?php echo rpos_icon('envelope'); ?><?php echo rpos_t('rpos_plan_notice_upgrade'); ?></a></p>
<?php endif; ?>
<div id="home_module_list" class="rpos-home-tiles phone:tw-grid phone:tw-grid-cols-4 phone:tw-gap-x-1 phone:tw-gap-y-3.5 phone:tw-px-0 phone:tw-py-4">
    <?php foreach ($modules as $module) : ?>
        <?php $id = $module['module_id']; ?>
        <div class="home-module tw-m-1 tw-inline-block tw-min-w-[7em] tw-p-3 tw-text-center phone:tw-m-0 phone:tw-min-w-0 phone:tw-p-1.5" title="<?php echo rpos_t('module_' . $id . '_desc'); ?>">
            <a class="tw-block" href="<?php echo rpos_url($id); ?>">
                <?php echo rpos_module_icon($id, \Radiance\Lang::line('module_' . $id)); ?>
            </a>
            <a class="tw-block phone:tw-break-words phone:tw-leading-tight" href="<?php echo rpos_url($id); ?>"><?php echo rpos_t('module_' . $id); ?></a>
        </div>
    <?php endforeach; ?>
</div>

<?php
$rail ??= null;
$rpos_grid = '';
if ($rail !== null) {
    // the rows above the band, each at least a figure tile tall; the band's own row as tall as its cards
    $rpos_grid = ' style="--t-head: ' . ($rail['tablet'] - 1) . '; --d-head: ' . ($rail['wide'] - 1) . '"';
}
?>
<div class="rpos-home-today<?php echo $rail !== null ? ' has-rail' : ''; ?>" aria-label="<?php echo rpos_t('rpos_home_today'); ?>"<?php echo $rpos_grid; ?>>
    <?php foreach ($panels as $rpos_panel) : ?>
    <?php
    $rpos_place = '';
    foreach (['wide' => 'd', 'tablet' => 't', 'phone' => 'p'] as $rpos_size => $rpos_key) {
        $rpos_tile = $bento[$rpos_size][$rpos_panel];
        $rpos_place .= '--' . $rpos_key . '-c: ' . $rpos_tile['col'] . '; --' . $rpos_key . '-r: ' . $rpos_tile['row'] . '; --' . $rpos_key . '-w: ' . $rpos_tile['w'] . '; --' . $rpos_key . '-h: ' . $rpos_tile['h'] . '; ';
    }
    ?>
    <section class="rpos-home-panel rpos-home-panel-<?php echo $rpos_panel; ?>" style="<?php echo trim($rpos_place); ?>" hx-get="<?php echo rpos_e(rpos_url('home/panel/' . $rpos_panel)); ?>" hx-trigger="load" hx-swap="innerHTML" aria-busy="true">
        <h2 class="rpos-home-panel-title"><?php echo $rpos_titles[$rpos_panel]; ?></h2>
        <?php if ($rpos_panel === 'sales_week' || $rpos_panel === 'my_week') : ?>
        <div class="rpos-home-panel-skeleton" aria-hidden="true">
            <span class="rpos-skeleton-bar" style="width: 34%"></span>
            <span class="rpos-home-columns-skeleton">
                <?php foreach ([46, 72, 38, 88, 60, 52, 30] as $rpos_h) : ?><span class="rpos-skeleton-box" style="height: <?php echo $rpos_h; ?>%"></span><?php endforeach; ?>
            </span>
        </div>
        <?php elseif ($rpos_panel === 'operations') : ?>
        <div class="rpos-home-panel-skeleton rpos-home-ops-skeleton" aria-hidden="true">
            <span class="rpos-skeleton-bar" style="width: 38%"></span>
            <span class="rpos-skeleton-box"></span>
        </div>
        <?php elseif ($rpos_panel === 'top_items') : ?>
        <div class="rpos-home-panel-skeleton" aria-hidden="true">
            <?php foreach ([92, 74, 58, 44, 30] as $rpos_w) : ?><span class="rpos-skeleton-bar" style="width: <?php echo $rpos_w; ?>%"></span><?php endforeach; ?>
        </div>
        <?php else : ?>
        <div class="rpos-home-panel-skeleton" aria-hidden="true">
            <span class="rpos-skeleton-bar" style="width: 46%"></span>
            <span class="rpos-skeleton-bar" style="width: 82%"></span>
            <span class="rpos-skeleton-bar" style="width: 64%"></span>
        </div>
        <?php endif; ?>
    </section>
    <?php if ($rpos_panel === 'notices' && $rail !== null) { require __DIR__ . '/foryou.php'; } /* the band, after the first band's panels (#179) */ ?>
    <?php endforeach; ?>
</div>
</div>
