<?php
/*
 * One "Today" panel of the Home page (Home::panel), with its title, put in place of its skeleton.
 * $panel: today ($branches, $sales), notices ($notices, $total), low_stock / expiring ($stock), news ($news)
 */
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;

$rpos_date = static function (string $ymd): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));

    return $d ? $d->format(AppConfig::get('dateformat', 'm/d/Y')) : $ymd;
};
$rpos_now = date(AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'));
?>
<?php if ($panel === 'today') : ?>
    <?php $rpos_total = array_sum(array_column($branches, 'sale_price')); ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('rpos_home_my_sales'); ?></h2>
    <p class="rpos-home-figure" data-rpos-countup><?php echo rpos_e(Money::format($rpos_total)); ?></p>
    <p class="rpos-home-sub">
        <?php echo $sales === 0 ? rpos_t('rpos_home_no_sales') : ($sales === 1 ? rpos_t('rpos_home_sales_count_one') : rpos_e(Lang::line('rpos_home_sales_count', (string) $sales))); ?>
    </p>
    <?php if (count($branches) > 1) : ?>
    <ul class="rpos-home-list">
        <?php foreach ($branches as $rpos_branch) : ?>
        <li><span><?php echo rpos_e($rpos_branch['location_name']); ?></span><b><?php echo rpos_e(Money::format($rpos_branch['sale_price'])); ?></b></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <p class="rpos-home-more"><?php echo Table_list::dialog_link(rpos_url('home/remittance'), Lang::line('radiance_my_remittance_title', $rpos_now), rpos_t('rpos_home_open_remittance') . ' &rarr;', [], 'a', 'modal-dlg'); ?></p>

<?php elseif ($panel === 'notices') : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('rpos_home_notices'); ?><?php if ($total > 0) : ?> <span class="rpos-home-count"><?php echo (int) $total; ?></span><?php endif; ?></h2>
    <?php if ($notices === []) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t('notices_no_notices_to_display'); ?></p>
    <?php else : ?>
    <ul class="rpos-home-list rpos-home-notices">
        <?php foreach ($notices as $rpos_notice) : ?>
        <?php $rpos_category = strtolower((string) $rpos_notice['category']); ?>
        <li>
            <span class="rpos-home-notice-title"><?php echo rpos_e(trim(html_entity_decode(strip_tags((string) $rpos_notice['title'])))); ?></span>
            <span class="rpos-home-meta"><?php echo rpos_e(Lang::line('radiance_notice_category_' . $rpos_category)); ?> · <?php echo rpos_e($rpos_date((string) $rpos_notice['created_at'])); ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <p class="rpos-home-more"><?php echo Table_list::dialog_link(rpos_url('home/notice'), Lang::line('radiance_notice_board_title', $rpos_now), rpos_t('rpos_home_open_board') . ' &rarr;', [], 'a', 'modal-dlg'); ?></p>

<?php elseif ($panel === 'low_stock' || $panel === 'expiring') : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t($panel === 'low_stock' ? 'rpos_home_low_stock' : 'rpos_home_expiring'); ?><?php if ($stock['count'] > 0) : ?> <span class="rpos-home-count rpos-home-count-warn"><?php echo (int) $stock['count']; ?></span><?php endif; ?></h2>
    <?php if ($stock['rows'] === []) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t($panel === 'low_stock' ? 'rpos_home_low_stock_none' : 'rpos_home_expiring_none'); ?></p>
    <?php else : ?>
    <ul class="rpos-home-list">
        <?php foreach ($stock['rows'] as $rpos_row) : ?>
        <li>
            <span class="rpos-home-item"><?php echo rpos_e($rpos_row['name']); ?><span class="rpos-home-meta"><?php echo rpos_e($rpos_row['location_name']); ?></span></span>
            <?php if ($panel === 'low_stock') : ?>
            <b><?php echo rpos_e(Money::format_quantity($rpos_row['quantity'])); ?> <span class="rpos-home-meta">/ <?php echo rpos_e(Money::format_quantity($rpos_row['reorder_level'])); ?></span></b>
            <?php else : ?>
            <b class="<?php echo $rpos_row['expired'] ? 'rpos-home-expired' : ''; ?>"><?php echo $rpos_row['expired'] ? rpos_t('rpos_home_expired') . ' · ' : ''; ?><?php echo rpos_e($rpos_date($rpos_row['expiration'])); ?></b>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($stock['count'] > count($stock['rows'])) : ?>
    <p class="rpos-home-meta rpos-home-and-more"><?php echo rpos_e(Lang::line('rpos_home_more_items', (string) ($stock['count'] - count($stock['rows'])))); ?></p>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($panel === 'low_stock') : ?>
    <p class="rpos-home-more"><a href="<?php echo rpos_e(rpos_url('reports/inventory_low')); ?>"><?php echo rpos_t('rpos_home_see_report'); ?> &rarr;</a></p>
    <?php endif; ?>

<?php else : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('radiance_news_heading'); ?></h2>
    <?php if ($news === []) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t('rpos_home_panel_failed'); ?></p>
    <?php else : ?>
    <ul class="rpos-home-news">
        <?php foreach ($news as $rpos_post) : ?>
        <li>
            <?php if ($rpos_post['date'] !== '') : ?><span class="rpos-home-meta"><?php echo rpos_e($rpos_post['date']); ?></span><?php endif; ?>
            <a href="<?php echo rpos_e($rpos_post['url']); ?>" target="_blank" rel="noopener"><?php echo rpos_e($rpos_post['title']); ?></a>
            <?php if ($rpos_post['summary'] !== '') : ?><span class="rpos-home-summary"><?php echo rpos_e($rpos_post['summary']); ?></span><?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
<?php endif; ?>
