<?php
/*
 * The cash count's slip (#94), a page of its own to print: 80 mm thermal paper by default, A4 with ?paper=a4. The
 * shop, the cash count's number, who opened and closed it and when, what the drawer should hold line by line
 * (Cashup_store::reconcile), the cash counted, SHORT / OVER in words, the count by denomination when there was one,
 * the shift's other payments, the remark (Description), and two lines to sign. Always black on white (paper); the
 * buttons (Print, the other paper, back) are not printed.
 * @var array $cashup Cashup_store::cashup()
 * @var bool $open still open: not counted yet
 * @var array $figures Cashup_store::reconcile()
 * @var array|null $count Cashup_store::count()
 * @var string $paper '80' | 'a4'
 * @var string $shop
 * @var string $address
 * @var string $opened
 * @var string $closed
 * @var string $printed
 * @var callable(int): string $money
 * @var callable(int): string $signed
 * @var callable(int): string $amount_text
 * @var string $currency_symbol
 */
$rpos_id = (int) $cashup['cashup_id'];
$rpos_name = static fn (string $who): string => trim(($cashup[$who . '_first_name'] ?? '') . ' ' . ($cashup[$who . '_last_name'] ?? ''));
$rpos_so = $figures['short_over'];
$rpos_state = $rpos_so === null ? 'pending' : ($rpos_so < 0 ? 'short' : ($rpos_so > 0 ? 'over' : 'even'));
$rpos_other = $paper === 'a4' ? '80' : 'a4';
$rpos_line = static fn (string $label, string $value, string $class = ''): string => '<tr' . ($class !== '' ? ' class="' . $class . '"' : '') . '><th scope="row">' . $label . '</th><td>' . rpos_e($value) . '</td></tr>';
?>
<!doctype html>
<html lang="<?php echo rpos_e(\Radiance\Lang::code()); ?>" id="rpos">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?php echo rpos_e(($shop !== '' ? $shop . ' | ' : '') . \Radiance\Lang::line('rpos_cashups_slip_title') . ' #' . $rpos_id); ?></title>
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/radiance-base.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-icons.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/tailwind.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
    <style>@page { size: <?php echo $paper === 'a4' ? 'A4 portrait; margin: 15mm' : '80mm auto; margin: 3mm'; ?>; }</style>
</head>
<body class="rpos-cashup-slip-page rpos-cashup-slip-<?php echo $paper === 'a4' ? 'a4' : '80'; ?>">
    <div class="rpos-cashup-slip-bar print_hide">
        <button type="button" class="tw-btn tw-btn-primary tw-btn-sm" onclick="(window.RposPrinter ? window.RposPrinter.print(true) : window.print())">
            <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_cashups_slip_print'); ?>
        </button>
        <a class="tw-btn tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups/slip/' . $rpos_id) . ($rpos_other === 'a4' ? '?paper=a4' : '')); ?>">
            <?php echo rpos_icon('print'); ?><?php echo rpos_t($rpos_other === 'a4' ? 'rpos_cashups_slip_paper_a4' : 'rpos_cashups_slip_paper_80'); ?>
        </a>
        <a class="tw-btn tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups')); ?>"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_cashups_slip_back'); ?></a>
    </div>

    <main class="rpos-cashup-slip" data-rpos-escpos="slip" data-rpos-direct-failed="<?php echo rpos_t('common_direct_print_failed'); ?>" data-rpos-direct-reasons="<?php echo rpos_e((string) json_encode(['usb_held' => \Radiance\Lang::line('common_direct_print_usb_held'), 'usb_busy' => \Radiance\Lang::line('common_direct_print_usb_busy'), 'no_bluetooth' => \Radiance\Lang::line('common_direct_print_no_bluetooth'), 'serial_open' => \Radiance\Lang::line('common_direct_print_serial_open')], JSON_UNESCAPED_UNICODE)); ?>" aria-labelledby="rpos-cashup-slip-title">
        <header class="rpos-cashup-slip-head">
            <?php if ($shop !== '') : ?><div class="rpos-cashup-slip-shop"><?php echo rpos_e($shop); ?></div><?php endif; ?>
            <?php if ($address !== '') : ?><div class="rpos-cashup-slip-address"><?php echo nl2br(rpos_e($address)); ?></div><?php endif; ?>
            <h1 class="rpos-cashup-slip-title" id="rpos-cashup-slip-title"><?php echo rpos_t('rpos_cashups_slip_title'); ?> #<?php echo $rpos_id; ?></h1>
            <?php // which shift of its day (#110) ?>
            <?php if (($shift ?? 0) > 0) : ?><div class="rpos-cashup-slip-shift"><?php echo rpos_t('rpos_cashups_shift', (string) $shift); ?></div><?php endif; ?>
            <?php if ((int) $cashup['deleted'] !== 0) : ?><div class="rpos-cashup-slip-deleted"><?php echo rpos_t('cashups_is_deleted'); ?></div><?php endif; ?>
        </header>

        <table class="rpos-cashup-slip-table">
            <tbody>
                <?php echo $rpos_line(rpos_t('cashups_open_date'), $opened); ?>
                <?php echo $rpos_line(rpos_t('cashups_open_employee'), $rpos_name('open')); ?>
                <?php if ($open) : ?>
                    <tr><td colspan="2" class="rpos-cashup-slip-note"><?php echo rpos_t('rpos_cashups_slip_still_open'); ?></td></tr>
                <?php else : ?>
                    <?php echo $rpos_line(rpos_t('cashups_close_date'), $closed); ?>
                    <?php echo $rpos_line(rpos_t('cashups_close_employee'), $rpos_name('close')); ?>
                <?php endif; ?>
            </tbody>
        </table>

        <h2 class="rpos-cashup-slip-sub"><?php echo rpos_t('rpos_cashups_reconcile_title'); ?></h2>
        <table class="rpos-cashup-slip-table">
            <tbody>
                <?php echo $rpos_line(rpos_t('cashups_open_amount_cash'), $money($figures['opening'])); ?>
                <?php echo $rpos_line('+ ' . rpos_t('rpos_cashups_cash_sales'), $money($figures['cash_sales'])); ?>
                <?php echo $rpos_line('&minus; ' . rpos_t('rpos_cashups_cash_refunds'), $money($figures['cash_refunds'])); ?>
                <?php if ((int) $figures['transfer'] !== 0 || empty($figures['moves'])) : /* the typed In/Out Cash; moves from the register (#249) instead */ ?>
                <?php echo $rpos_line('&plusmn; ' . rpos_t('cashups_transfer_amount_cash'), $signed($figures['transfer'])); ?>
                <?php endif; ?>
                <?php echo $rpos_line('&minus; ' . rpos_t('rpos_cashups_cash_expenses'), $money($figures['cash_expenses'])); ?>
<?php if (!empty($figures['moves'])) : /* #249: the drawer's own cash in / out from the register, each move listed */ ?>
                <?php echo $rpos_line('&plusmn; ' . rpos_t('rpos_cashups_drawer_line'), $signed((int) $figures['cash_moves'])); ?>
                <?php foreach ($figures['moves'] as $rpos_m) : if ($rpos_m['voided_at'] !== null) { continue; } ?>
                <?php echo $rpos_line('&nbsp;&nbsp;' . rpos_e(date('h:i A', strtotime((string) $rpos_m['created_at'])) . ' ' . \Radiance\Lang::line(Cash_moves::REASON_LINES[$rpos_m['reason']] ?? 'rpos_cashups_drawer_reason_other')), ($rpos_m['direction'] === 'in' ? '+' : '-') . $money((int) $rpos_m['amount'])); ?>
                <?php endforeach; ?>
<?php endif; ?>
<?php if (!empty($figures['wallet_line'])) : /* #212: the shift's cash-in and cash-out money */ ?>
                <?php echo $rpos_line('&plusmn; ' . rpos_t('rpos_ewallet_drawer_line'), $signed((int) $figures['wallet_cash'])); ?>
<?php endif; ?>
                <?php echo $rpos_line('= ' . rpos_t('rpos_cashups_expected'), $money($figures['expected']), 'rpos-cashup-slip-strong'); ?>
                <?php echo $rpos_line(rpos_t('rpos_cashups_counted'), $figures['counted'] === null ? '—' : $money($figures['counted']), 'rpos-cashup-slip-strong'); ?>
                <?php if (($figures['gcash_counted'] ?? null) !== null) : ?>
                    <?php /* GCash as the cashier read it from the GCash app (#166) */ ?>
                    <?php echo $rpos_line(rpos_t('rpos_cashups_gcash_expected'), $money((int) $figures['gcash_expected'])); ?>
                    <?php echo $rpos_line(rpos_t('rpos_cashups_gcash_counted'), $money((int) $figures['gcash_counted'])); ?>
                    <?php $rpos_gso = (int) $figures['gcash_short_over']; ?>
                    <?php echo $rpos_line(rpos_t('rpos_cashups_gcash'), $rpos_gso === 0 ? rpos_t('rpos_cashups_badge_even') : (($rpos_gso < 0 ? rpos_t('rpos_cashups_badge_short') : rpos_t('rpos_cashups_badge_over')) . ' ' . $money(abs($rpos_gso))), 'rpos-cashup-slip-strong'); ?>
                <?php endif; ?>
            </tbody>
        </table>
        <p class="rpos-cashup-slip-verdict rpos-cashup-slip-<?php echo $rpos_state; ?>">
            <?php if ($rpos_state === 'pending') : ?>
                <?php echo rpos_t('rpos_cashups_slip_still_open'); ?>
            <?php else : ?>
                <b><?php echo match ($rpos_state) {
                    'short' => rpos_t('rpos_cashups_badge_short') . ' ' . rpos_e($money(abs($rpos_so))),
                    'over' => rpos_t('rpos_cashups_badge_over') . ' ' . rpos_e($money(abs($rpos_so))),
                    default => rpos_t('rpos_cashups_badge_even'),
                }; ?></b><br>
                <?php echo match ($rpos_state) {
                    'short' => rpos_t('rpos_cashups_words_short', $money(abs($rpos_so))),
                    'over' => rpos_t('rpos_cashups_words_over', $money(abs($rpos_so))),
                    default => rpos_t('rpos_cashups_words_even'),
                }; ?>
            <?php endif; ?>
        </p>

<?php echo $wallets_html ?? ''; ?>
        <?php if ($count !== null && $count['denominations'] !== []) : ?>
            <h2 class="rpos-cashup-slip-sub"><?php echo rpos_t('rpos_cashups_denominations_slip'); ?></h2>
            <table class="rpos-cashup-slip-table">
                <tbody>
                    <?php foreach (Cashup_rules::DENOMINATIONS as $rpos_value) : ?>
                        <?php if (!isset($count['denominations'][$rpos_value])) { continue; } ?>
                        <?php echo $rpos_line(rpos_e($currency_symbol . Cashup_rules::denomination_label($rpos_value)) . ' &times; ' . (int) $count['denominations'][$rpos_value], $amount_text($rpos_value * $count['denominations'][$rpos_value])); ?>
                    <?php endforeach; ?>
                    <?php echo $rpos_line(rpos_t('rpos_cashups_denomination_total'), $money($count['counted']), 'rpos-cashup-slip-strong'); ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2 class="rpos-cashup-slip-sub"><?php echo rpos_t('rpos_cashups_other_payments'); ?></h2>
        <table class="rpos-cashup-slip-table">
            <tbody>
                <?php if ($figures['other'] === []) : ?>
                    <tr><td colspan="2" class="rpos-cashup-slip-note"><?php echo rpos_t('rpos_cashups_other_none'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($figures['other'] as $rpos_type => $rpos_amount) : ?>
                    <?php echo $rpos_line(rpos_e((string) $rpos_type), $money($rpos_amount)); ?>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if (trim((string) $cashup['description']) !== '') : ?>
            <h2 class="rpos-cashup-slip-sub"><?php echo rpos_t('cashups_description'); ?></h2>
            <p class="rpos-cashup-slip-remark"><?php echo nl2br(rpos_e(trim((string) $cashup['description']))); ?></p>
        <?php endif; ?>

        <div class="rpos-cashup-slip-signs">
            <div><span class="rpos-cashup-slip-sign-line"></span><?php echo rpos_t('rpos_cashups_slip_counted_by'); ?></div>
            <div><span class="rpos-cashup-slip-sign-line"></span><?php echo rpos_t('rpos_cashups_slip_checked_by'); ?></div>
        </div>
        <p class="rpos-cashup-slip-printed"><?php echo rpos_t('rpos_cashups_slip_printed', $printed); ?></p>
    </main>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-escpos.js')); ?>" defer></script>
<script src="<?php echo rpos_e(rpos_asset('js/rpos-printer.js')); ?>" defer></script>
</body>
</html>
