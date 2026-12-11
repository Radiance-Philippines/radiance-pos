<?php
/*
 * The cash count slip's e-wallets (#212): each wallet counted with the shift, its balance from the app at the opening
 * and at the closing, what it should have held line by line, and SHORT / OVER against the figure kept with the count.
 * @var list<array{wallet: array, opening: ?array, closing: ?array, lines: ?array}> $rows
 */
$rpos_sline = static fn (string $label, string $value, string $class = ''): string => '<tr' . ($class !== '' ? ' class="' . $class . '"' : '') . '><th scope="row">' . $label . '</th><td>' . rpos_e($value) . '</td></tr>';
?>
<?php foreach ($rows as $rpos_row) : ?>
        <?php $rpos_ww = $rpos_row['wallet']; $rpos_wl = $rpos_row['lines']; $rpos_cl = $rpos_row['closing']; ?>
        <h2 class="rpos-cashup-slip-sub"><?php echo rpos_e((string) $rpos_ww['name']); ?></h2>
        <table role="presentation" class="rpos-cashup-slip-table">
            <tbody>
                <?php if ($rpos_row['opening'] !== null) : ?>
                    <?php echo $rpos_sline(rpos_t('rpos_ewallet_slip_opening', $time((string) $rpos_row['opening']['counted_at'])), $money((int) $rpos_row['opening']['counted'])); ?>
                <?php endif; ?>
                <?php if ($rpos_wl !== null) : ?>
                    <?php if ((int) $rpos_ww['takes_sales'] === 1) : ?>
                        <?php echo $rpos_sline('+ ' . rpos_t('rpos_ewallet_line_sales', (string) $rpos_ww['payment_type']), $money($rpos_wl['sales'] + $rpos_wl['refunds'])); ?>
                    <?php endif; ?>
                    <?php echo $rpos_sline('+ ' . rpos_t('rpos_ewallet_line_fees', (string) $rpos_ww['payment_type']), $money($rpos_wl['fees'])); ?>
                    <?php echo $rpos_sline('&minus; ' . rpos_t('rpos_ewallet_line_cash_in', (string) $rpos_wl['cash_in_n']), $money($rpos_wl['cash_in'])); ?>
                    <?php echo $rpos_sline('+ ' . rpos_t('rpos_ewallet_line_cash_out', (string) $rpos_wl['cash_out_n']), $money($rpos_wl['cash_out'])); ?>
                    <?php echo $rpos_sline('&minus; ' . rpos_t('rpos_ewallet_line_expenses', (string) $rpos_ww['payment_type'], (string) $rpos_wl['expenses_n']), $money($rpos_wl['expenses'])); ?>
                    <?php echo $rpos_sline('&plusmn; ' . rpos_t('rpos_ewallet_line_moved'), ($rpos_wl['moved'] < 0 ? '-' : '') . $money(abs($rpos_wl['moved']))); ?>
                <?php endif; ?>
                <?php if ($rpos_cl !== null) : ?>
                    <?php $rpos_off = (int) $rpos_cl['counted'] - (int) $rpos_cl['expected']; ?>
                    <?php echo $rpos_sline('= ' . rpos_t('rpos_ewallet_line_expected', (string) $rpos_ww['payment_type']), $money((int) $rpos_cl['expected']), 'rpos-cashup-slip-strong'); ?>
                    <?php echo $rpos_sline(rpos_t('rpos_ewallet_slip_closing', $time((string) $rpos_cl['counted_at'])), $money((int) $rpos_cl['counted']), 'rpos-cashup-slip-strong'); ?>
                    <?php echo $rpos_sline(rpos_e((string) $rpos_ww['payment_type']), $rpos_off === 0 ? \Radiance\Lang::line('rpos_cashups_badge_even') : \Radiance\Lang::line($rpos_off < 0 ? 'rpos_cashups_badge_short' : 'rpos_cashups_badge_over') . ' ' . $money(abs($rpos_off)), 'rpos-cashup-slip-strong'); ?>
                <?php endif; ?>
            </tbody>
        </table>
<?php endforeach; ?>
