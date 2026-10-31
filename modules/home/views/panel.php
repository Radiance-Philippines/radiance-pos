<?php
/*
 * One "Today" panel of the Home page (Home::panel), with its title, put in place of its skeleton.
 * $panel: today ($branches, $sales), shop_today ($days: today only, $report_url, $failed?), sales_week ($days, $report_url, $failed?),
 * my_week (the person's own week, #96: $days, $report_url or null), notices ($notices, $total),
 * low_stock / expiring ($stock), top_items ($items, $report_url, $failed?), operations (#112: $ops: Report_operations_page::figures,
 * $busiest, $report_url, $failed?), news ($news)
 * The two charts are plain HTML bars (one series each, so no legend: the title names it), each bar's figures in a tip
 * on hover or tap (focus) and in its accessible name; the report the link opens is the table view. Each panel's links
 * at its foot carry their icon (#179), as buttons do.
 */
use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Money;

$rpos_date = static function (string $ymd): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));

    return $d ? $d->format(AppConfig::get('dateformat', 'm/d/Y')) : $ymd;
};
$rpos_now = date(AppConfig::get('dateformat', 'm/d/Y') . ' ' . AppConfig::get('timeformat', 'h:i:s A'));
// ₱850, ₱12.3K, ₱1.2M: the figure on a bar's cap (the tip has the exact amount)
$rpos_compact = static function (int $centavos): string {
    $pesos = abs($centavos) / 100;
    [$value, $unit] = $pesos >= 1000000 ? [$pesos / 1000000, 'M'] : ($pesos >= 1000 ? [$pesos / 1000, 'K'] : [$pesos, '']);
    $text = $unit === '' ? number_format($value, 0) : rtrim(rtrim(number_format($value, 1), '0'), '.') . $unit;

    return ($centavos < 0 ? '-' : '') . AppConfig::get('currency_symbol', '₱') . $text;
};
// a list tile with nothing in it: a quiet check mark (Lucide circle-check) and the sentence, in the tile's middle
$rpos_empty = static fn (string $key): string => '<div class="rpos-home-empty-state"><svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg><p class="rpos-home-empty">' . rpos_t($key) . '</p></div>';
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
    <p class="rpos-home-more"><?php echo Table_list::dialog_link(rpos_url('home/remittance'), Lang::line('radiance_my_remittance_title', $rpos_now), rpos_icon('piggy-bank') . rpos_t('rpos_home_open_remittance'), [], 'a', 'modal-dlg'); ?></p>

<?php elseif ($panel === 'shop_today') : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('rpos_home_shop_today'); ?></h2>
    <?php if (!empty($failed)) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t('rpos_home_panel_failed'); ?></p>
    <?php else : ?>
    <?php $rpos_count = (int) $days[0]['sales']; ?>
    <p class="rpos-home-figure"><?php echo rpos_e(Money::format((int) $days[0]['amount'])); ?></p>
    <p class="rpos-home-sub"><?php echo $rpos_count === 0 ? rpos_t('rpos_home_shop_no_sales') : ($rpos_count === 1 ? rpos_t('rpos_home_sales_count_one') : rpos_e(Lang::line('rpos_home_sales_count', (string) $rpos_count))); ?></p>
    <?php endif; ?>
    <p class="rpos-home-more"><a href="<?php echo rpos_e($report_url); ?>"><?php echo rpos_icon('stats'); ?><?php echo rpos_t('rpos_home_see_report'); ?></a></p>

<?php elseif ($panel === 'sales_week' || $panel === 'my_week') : ?>
    <?php
    $rpos_week = array_sum(array_column($days, 'amount'));
    $rpos_count = array_sum(array_column($days, 'sales'));
    $rpos_top = max(1, max(array_map(static fn (array $d): int => max(0, $d['amount']), $days)));
    $rpos_weekdays = explode(',', Lang::line('rpos_home_weekdays'));
    $rpos_last = count($days) - 1;
    $rpos_peak = array_search(max(array_column($days, 'amount')), array_column($days, 'amount'), true);
    ?>
    <?php $rpos_mine = $panel === 'my_week'; ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t($rpos_mine ? 'rpos_home_my_week' : 'rpos_home_sales_week'); ?></h2>
    <?php if (!empty($failed)) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t('rpos_home_panel_failed'); ?></p>
    <?php else : ?>
    <p class="rpos-home-figure"><?php echo rpos_e(Money::format($rpos_week)); ?></p>
    <p class="rpos-home-sub"><?php echo $rpos_count === 0 ? rpos_t($rpos_mine ? 'rpos_home_my_week_none' : 'rpos_home_week_none') : ($rpos_count === 1 ? rpos_t('rpos_home_sales_count_one') : rpos_e(Lang::line('rpos_home_sales_count', (string) $rpos_count))); ?></p>
    <?php /* a wave, not bars (owner, 2026-10-25: "instead of bar graph make this line / wave???", #75): one smooth line over the days' columns; each column keeps its point, its tip and its day */ ?>
    <?php $rpos_wave = Home_dashboard::wave(array_map(static fn (array $d): int => (int) $d['amount'], $days)); ?>
    <div class="rpos-home-wave">
    <svg class="rpos-home-wave-svg" viewBox="0 0 700 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
        <defs><linearGradient id="rpos-home-wave-fill-<?php echo rpos_e($panel); ?>" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="currentColor" stop-opacity=".26"/><stop offset="1" stop-color="currentColor" stop-opacity="0"/></linearGradient></defs>
        <path class="rpos-home-wave-area" d="<?php echo rpos_e($rpos_wave['area']); ?>" fill="url(#rpos-home-wave-fill-<?php echo rpos_e($panel); ?>)"/>
        <path class="rpos-home-wave-line" d="<?php echo rpos_e($rpos_wave['line']); ?>" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
    </svg>
    <ol class="rpos-home-columns">
        <?php foreach ($days as $rpos_i => $rpos_day) : ?>
        <?php
        $rpos_d = DateTimeImmutable::createFromFormat('!Y-m-d', $rpos_day['date']);
        $rpos_weekday = $rpos_weekdays[(int) $rpos_d->format('w')] ?? $rpos_d->format('D');
        $rpos_sales = $rpos_day['sales'] === 1 ? Lang::line('rpos_home_sales_count_one') : Lang::line('rpos_home_sales_count', (string) $rpos_day['sales']);
        $rpos_tip = $rpos_weekday . ' ' . $rpos_date($rpos_day['date']) . ' · ' . Money::format($rpos_day['amount']) . ' · ' . $rpos_sales;
        $rpos_label = $rpos_day['amount'] > 0 && ($rpos_i === $rpos_last || $rpos_i === $rpos_peak);
        ?>
        <li class="rpos-home-column<?php echo $rpos_i === $rpos_last ? ' is-today' : ''; ?>" tabindex="0" aria-label="<?php echo rpos_e($rpos_tip); ?>" style="--rpos-i: <?php echo (int) $rpos_i; ?>">
            <span class="rpos-home-column-plot" aria-hidden="true">
                <span class="rpos-home-column-area" style="--rpos-h: <?php echo round(max(0, $rpos_day['amount']) / $rpos_top * 100, 2); ?>%">
                    <span class="rpos-home-column-dot"></span>
                    <?php if ($rpos_label) : ?><span class="rpos-home-column-value"><?php echo rpos_e($rpos_compact($rpos_day['amount'])); ?></span><?php endif; ?>
                </span>
            </span>
            <span class="rpos-home-column-day" aria-hidden="true"><?php echo rpos_e($rpos_weekday); ?><small><?php echo (int) $rpos_d->format('j'); ?></small></span>
            <span class="rpos-home-tip" aria-hidden="true"><?php echo rpos_e($rpos_tip); ?></span>
        </li>
        <?php endforeach; ?>
    </ol>
    </div>
    <?php endif; ?>
    <?php if ($report_url !== null) : ?>
    <p class="rpos-home-more"><a href="<?php echo rpos_e($report_url); ?>"><?php echo rpos_icon('stats'); ?><?php echo rpos_t('rpos_home_see_report'); ?></a></p>
    <?php endif; ?>

<?php elseif ($panel === 'top_items') : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('rpos_home_top_items'); ?></h2>
    <?php if (!empty($failed)) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t('rpos_home_panel_failed'); ?></p>
    <?php elseif ($items['rows'] === []) : ?>
    <?php echo $rpos_empty('rpos_home_top_none'); ?>
    <?php else : ?>
    <?php $rpos_most = max(1, $items['rows'][0]['quantity']); ?>
    <ol class="rpos-home-bars">
        <?php foreach ($items['rows'] as $rpos_i => $rpos_item) : ?>
        <?php
        $rpos_quantity = Money::format_quantity(Money::rescale($rpos_item['quantity'], $items['scale'], 3));
        $rpos_tip = $rpos_item['name'] . ' · ' . Lang::line('rpos_home_sold', $rpos_quantity) . ' · ' . Money::format($rpos_item['subtotal']);
        ?>
        <li class="rpos-home-bar-row" tabindex="0" aria-label="<?php echo rpos_e($rpos_tip); ?>" style="--rpos-i: <?php echo (int) $rpos_i; ?>">
            <span class="rpos-home-bar-name" aria-hidden="true"><?php echo rpos_e($rpos_item['name']); ?></span>
            <span class="rpos-home-bar-track" aria-hidden="true">
                <span class="rpos-home-bar" style="width: <?php echo round($rpos_item['quantity'] / $rpos_most * 100, 2); ?>%"></span>
                <b><?php echo rpos_e($rpos_quantity); ?></b>
            </span>
            <span class="rpos-home-tip" aria-hidden="true"><?php echo rpos_e($rpos_tip); ?></span>
        </li>
        <?php endforeach; ?>
    </ol>
    <?php endif; ?>
    <p class="rpos-home-more"><a href="<?php echo rpos_e($report_url); ?>"><?php echo rpos_icon('stats'); ?><?php echo rpos_t('rpos_home_see_report'); ?></a></p>

<?php elseif ($panel === 'notices') : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('rpos_home_notices'); ?><?php if ($total > 0) : ?> <span class="rpos-home-count"><?php echo (int) $total; ?></span><?php endif; ?></h2>
    <?php if ($notices === []) : ?>
    <?php echo $rpos_empty('notices_no_notices_to_display'); ?>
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
    <p class="rpos-home-more"><?php echo Table_list::dialog_link(rpos_url('home/notice'), Lang::line('rpos_notice_board_title'), rpos_icon('bell') . rpos_t('rpos_home_open_board'), [], 'a', 'modal-dlg'); ?></p>

<?php elseif ($panel === 'low_stock' || $panel === 'expiring') : ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t($panel === 'low_stock' ? 'rpos_home_low_stock' : 'rpos_home_expiring'); ?><?php if ($stock['count'] > 0) : ?> <span class="rpos-home-count rpos-home-count-warn"><?php echo (int) $stock['count']; ?></span><?php endif; ?></h2>
    <?php if ($stock['rows'] === []) : ?>
    <?php echo $rpos_empty($panel === 'low_stock' ? 'rpos_home_low_stock_none' : 'rpos_home_expiring_none'); ?>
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
    <p class="rpos-home-more"><?php if (!empty($can_order) && $stock['count'] > 0) : ?><a href="<?php echo rpos_e(rpos_url('orders/low_stock')); ?>"><?php echo rpos_icon('package-plus'); ?><?php echo rpos_t('rpos_home_start_order'); ?></a><?php endif; ?><a href="<?php echo rpos_e(rpos_url('reports/inventory_low')); ?>"><?php echo rpos_icon('stats'); ?><?php echo rpos_t('rpos_home_see_report'); ?></a></p>
    <?php endif; ?>

<?php elseif ($panel === 'operations') : ?>
    <?php /* #112: the Operations heatmap's last 90 days in small: the suggested hours, the busiest hour, the week's grid (a link to the report, whose tips and table have every figure) */ ?>
    <h2 class="rpos-home-panel-title"><?php echo rpos_t('rpos_home_operations'); ?> <span class="rpos-home-meta">· <?php echo rpos_t('rpos_home_operations_period'); ?></span></h2>
    <?php if (!empty($failed)) : ?>
    <p class="rpos-home-empty"><?php echo rpos_t('rpos_home_panel_failed'); ?></p>
    <?php elseif ($ops['grid'] === null) : ?>
    <?php echo $rpos_empty('rpos_home_operations_none'); ?>
    <?php else : ?>
    <?php
    $rpos_grid = $ops['grid'];
    $rpos_names = Report_operations::weekday_names();
    // the hours of the clock that had a sale, so the cells are as wide as the tile allows
    $rpos_active = [];
    $rpos_max = 0.0;
    foreach ($rpos_grid['cells'] as $rpos_w => $rpos_row) {
        foreach ($rpos_row as $rpos_h => $rpos_cell) {
            if ($rpos_cell['n'] > 0) {
                $rpos_active[] = $rpos_h;
                $rpos_max = max($rpos_max, Report_operations::average($rpos_cell, 'count', $rpos_grid['days'][$rpos_w]));
            }
        }
    }
    $rpos_first = min($rpos_active);
    $rpos_last = max($rpos_active);
    ?>
    <div class="rpos-home-ops">
        <div class="rpos-home-ops-suggest">
            <p class="rpos-home-meta"><?php echo rpos_t('rpos_home_operations_suggest'); ?></p>
            <?php if ($ops['suggestion']['groups'] === []) : ?>
            <p class="rpos-home-sub"><?php echo rpos_t('rpos_home_operations_few'); ?></p>
            <?php else : ?>
            <ul class="rpos-home-ops-hours">
                <?php foreach ($ops['suggestion']['groups'] as $rpos_group) : ?>
                <li><span><?php echo rpos_e(Report_operations::days_text($rpos_group['days'])); ?></span><b><?php echo rpos_e(Report_operations::hours_text($rpos_group['open'], $rpos_group['close'])); ?></b></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($busiest !== null && $busiest[0] > 0) : ?>
            <p class="rpos-home-sub"><?php echo rpos_e(Lang::line('rpos_home_operations_busiest', $rpos_names[$busiest[0]] . ' ' . Report_operations::hour_text($busiest[1]), Report_operations::figure($busiest[2]))); ?></p>
            <?php endif; ?>
        </div>
        <div class="rpos-home-ops-chart">
            <a class="rpos-home-ops-grid" href="<?php echo rpos_e($report_url); ?>" aria-label="<?php echo rpos_t('rpos_home_operations_grid'); ?>" style="--cols: <?php echo $rpos_last - $rpos_first + 1; ?>">
                <?php foreach ($rpos_grid['cells'] as $rpos_w => $rpos_row) : ?>
                <span class="rpos-home-ops-day" aria-hidden="true"><?php echo rpos_e($rpos_names[$rpos_w]); ?></span>
                <?php for ($rpos_h = $rpos_first; $rpos_h <= $rpos_last; $rpos_h++) : ?>
                <?php $rpos_avg = Report_operations::average($rpos_row[$rpos_h], 'count', $rpos_grid['days'][$rpos_w]); ?>
                <span class="rpos-home-ops-cell rpos-home-h<?php echo Report_operations::step($rpos_avg, $rpos_max); ?>" aria-hidden="true" title="<?php echo rpos_e(Lang::line('rpos_home_operations_cell', $rpos_names[$rpos_w], Report_operations::hour_text($rpos_h), Report_operations::figure($rpos_avg))); ?>"></span>
                <?php endfor; ?>
                <?php endforeach; ?>
                <span aria-hidden="true"></span>
                <?php for ($rpos_h = $rpos_first; $rpos_h <= $rpos_last; $rpos_h++) : ?>
                <span class="rpos-home-ops-hour" aria-hidden="true"><?php echo ($rpos_h - $rpos_first) % 3 === 0 ? rpos_e(Report_operations::hour_label($rpos_h)) : ''; ?></span>
                <?php endfor; ?>
            </a>
            <p class="rpos-home-ops-legend" aria-hidden="true"><?php echo rpos_t('rpos_home_operations_fewer'); ?>
                <?php for ($rpos_s = 0; $rpos_s <= Report_operations::STEPS; $rpos_s++) : ?><span class="rpos-home-ops-swatch rpos-home-h<?php echo $rpos_s; ?>"></span><?php endfor; ?>
                <?php echo rpos_t('rpos_home_operations_more'); ?></p>
        </div>
    </div>
    <?php endif; ?>
    <p class="rpos-home-more"><a href="<?php echo rpos_e($report_url); ?>"><?php echo rpos_icon('layout-grid'); ?><?php echo rpos_t('rpos_home_operations_open'); ?></a></p>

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
