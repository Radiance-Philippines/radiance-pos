<?php
/*
 * Reports > Sales > E-wallet services (#212; docs/study-212 screen 6): the dates, the branch and the wallet; Print and
 * CSV; tiles of the totals (fees invoiced, cash-ins sent, cash-outs received, the closing checks that were off); then
 * per day and wallet, newest first: cash-in and cash-out (how many · how much), the fees, the fund-in fees, the day's
 * first and last balance from the app and its check. The whole width; on a phone compact cards. The money sent and
 * received is in no sales report, only here and on the cash count's slip; the fees are in every sales report too.
 * @var list<array> $rows Wallet_store::days()
 * @var array<string, int> $totals
 * @var array<int, string> $names wallet id => name
 * @var list<array> $wallets
 * @var array<int, string> $locations
 */
$rpos_check = static function (array $r) use ($money): string {
    if ($r['counts'] === 0) {
        return '<span class="rpos-cashup-chip rpos-cashup-chip-none">—</span>';
    }

    return '<span class="rpos-cashup-chip rpos-cashup-chip-' . ($r['off'] < 0 ? 'short' : ($r['off'] > 0 ? 'over' : 'even')) . '">'
        . ($r['off'] === 0 ? rpos_t('rpos_cashups_badge_even') : rpos_t($r['off'] < 0 ? 'rpos_cashups_badge_short' : 'rpos_cashups_badge_over') . ' ' . rpos_e($money(abs($r['off'])))) . '</span>';
};
$rpos_query = static fn (array $extra): string => rpos_url('reports/ewallet_services') . '?' . http_build_query(array_filter(['start' => $start, 'end' => $end, 'location' => $location, 'wallet' => $wallet], static fn ($v): bool => $v !== null) + $extra);
$rpos_n = static fn (int $n, int $amount) => $n === 0 ? '—' : $n . ' · ' . $money($amount);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-ewallet.css')); ?>">
<section class="rpos-ew-report" aria-labelledby="rpos-ew-report-title">
    <header class="rpos-ew-report-head">
        <a class="tw-btn tw-btn-default tw-btn-sm print_hide" href="<?php echo rpos_e(rpos_url('reports')); ?>"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_ewallet_report_back'); ?></a>
        <h2 id="rpos-ew-report-title"><?php echo rpos_icon('wallet'); ?><?php echo rpos_t('rpos_ewallet_report_title'); ?></h2>
        <p><?php echo rpos_t('rpos_ewallet_report_lead'); ?></p>
    </header>
    <form class="rpos-ew-report-filters print_hide" method="get" action="<?php echo rpos_e(rpos_url('reports/ewallet_services')); ?>">
        <label><span><?php echo rpos_t('rpos_ewallet_report_from'); ?></span><input type="date" name="start" value="<?php echo rpos_e($start); ?>" class="tw-input tw-input-sm"></label>
        <label><span><?php echo rpos_t('rpos_ewallet_report_to'); ?></span><input type="date" name="end" value="<?php echo rpos_e($end); ?>" class="tw-input tw-input-sm"></label>
        <?php if (count($locations) > 1) : ?>
            <label><span><?php echo rpos_t('rpos_ewallet_set_branch'); ?></span>
                <select name="location" class="tw-input tw-input-sm">
                    <option value=""><?php echo rpos_t('rpos_ewallet_report_all_branches'); ?></option>
                    <?php foreach ($locations as $rpos_id => $rpos_name) : ?>
                        <option value="<?php echo (int) $rpos_id; ?>"<?php echo $location === (int) $rpos_id ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name); ?></option>
                    <?php endforeach; ?>
                </select></label>
        <?php endif; ?>
        <label><span><?php echo rpos_t('rpos_ewallet_wallet'); ?></span>
            <select name="wallet" class="tw-input tw-input-sm">
                <option value=""><?php echo rpos_t('rpos_ewallet_report_all_wallets'); ?></option>
                <?php foreach ($wallets as $rpos_w) : ?>
                    <option value="<?php echo (int) $rpos_w['wallet_id']; ?>"<?php echo $wallet === (int) $rpos_w['wallet_id'] ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_w['name']); ?></option>
                <?php endforeach; ?>
            </select></label>
        <button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('search'); ?><?php echo rpos_t('rpos_ewallet_report_show'); ?></button>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" onclick="window.print()"><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_ewallet_report_print'); ?></button>
        <a class="tw-btn tw-btn-default tw-btn-sm" href="<?php echo rpos_e($rpos_query(['format' => 'csv'])); ?>"><?php echo rpos_icon('file-spreadsheet'); ?>CSV</a>
    </form>
    <p class="rpos-ew-report-range"><?php echo rpos_e($day($start) . ' – ' . $day($end)); ?></p>

    <div class="rpos-ew-report-tiles">
        <div><span><?php echo rpos_t('rpos_ewallet_report_fees'); ?></span><b><?php echo rpos_e($money($totals['fees'])); ?></b><small><?php echo rpos_t('rpos_ewallet_report_services', (string) $totals['services']); ?></small></div>
        <div><span><?php echo rpos_t('rpos_ewallet_report_cash_in'); ?></span><b><?php echo rpos_e($money($totals['cash_in'])); ?></b><small><?php echo rpos_t('rpos_ewallet_report_services', (string) $totals['cash_in_n']); ?></small></div>
        <div><span><?php echo rpos_t('rpos_ewallet_report_cash_out'); ?></span><b><?php echo rpos_e($money($totals['cash_out'])); ?></b><small><?php echo rpos_t('rpos_ewallet_report_services', (string) $totals['cash_out_n']); ?></small></div>
        <div><span><?php echo rpos_t('rpos_ewallet_report_fund_in'); ?></span><b><?php echo rpos_e($money($totals['fund_in'])); ?></b><small><?php echo rpos_t('rpos_ewallet_report_fund_in_note'); ?></small></div>
        <div class="<?php echo $totals['counts_off'] > 0 ? 'is-off' : ''; ?>"><span><?php echo rpos_t('rpos_ewallet_report_counts_off'); ?></span><b><?php echo rpos_t('rpos_ewallet_report_of', (string) $totals['counts_off'], (string) $totals['counts']); ?></b><small><?php echo rpos_t('rpos_ewallet_report_counts_note'); ?></small></div>
    </div>

    <?php if ($rows === []) : ?>
        <p class="rpos-ew-today-none"><?php echo rpos_t('rpos_ewallet_report_none'); ?></p>
    <?php else : ?>
        <div class="rpos-ew-table-wrap">
            <table class="rpos-ew-table">
                <thead>
                    <tr>
                        <th scope="col"><?php echo rpos_t('rpos_ewallet_report_day'); ?></th>
                        <th scope="col"><?php echo rpos_t('rpos_ewallet_col_wallet'); ?></th>
                        <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_kind_cash_in'); ?></th>
                        <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_kind_cash_out'); ?></th>
                        <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_report_fees_col'); ?></th>
                        <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_report_fund_in_col'); ?></th>
                        <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_report_opening'); ?></th>
                        <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_report_closing'); ?></th>
                        <th scope="col"><?php echo rpos_t('rpos_ewallet_report_check'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $rpos_r) : ?>
                        <tr>
                            <td><?php echo rpos_e($day($rpos_r['day'])); ?></td>
                            <td><?php echo rpos_e((string) ($names[$rpos_r['wallet_id']] ?? '')); ?></td>
                            <td class="rpos-ew-num"><?php echo rpos_e($rpos_n($rpos_r['cash_in_n'], $rpos_r['cash_in'])); ?></td>
                            <td class="rpos-ew-num"><?php echo rpos_e($rpos_n($rpos_r['cash_out_n'], $rpos_r['cash_out'])); ?></td>
                            <td class="rpos-ew-num"><?php echo rpos_e($money($rpos_r['fees'])); ?></td>
                            <td class="rpos-ew-num"><?php echo rpos_e($money($rpos_r['fund_in'])); ?></td>
                            <td class="rpos-ew-num"><?php echo $rpos_r['opening'] === null ? '—' : rpos_e($money($rpos_r['opening'])); ?></td>
                            <td class="rpos-ew-num"><?php echo $rpos_r['closing'] === null ? '—' : rpos_e($money($rpos_r['closing'])); ?></td>
                            <td><?php echo $rpos_check($rpos_r); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <ul class="rpos-ew-cardlist">
            <?php foreach ($rows as $rpos_r) : ?>
                <li>
                    <b><?php echo rpos_e((string) ($names[$rpos_r['wallet_id']] ?? '') . ' · ' . $day($rpos_r['day'])); ?></b>
                    <span><?php echo rpos_t('rpos_ewallet_report_card', $money($rpos_r['fees']), (string) ($rpos_r['cash_in_n'] + $rpos_r['cash_out_n']), $rpos_r['closing'] === null ? '—' : $money($rpos_r['closing'])); ?></span>
                    <?php echo $rpos_check($rpos_r); ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p class="rpos-ew-card-note"><?php echo rpos_t('rpos_ewallet_report_note'); ?></p>
</section>
