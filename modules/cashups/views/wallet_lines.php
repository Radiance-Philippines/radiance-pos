<?php
/*
 * What a wallet should hold, line by line (#212, Wallet_store::lines): the last count from its app, its payment type's
 * sales (a wallet that takes them), the fees paid into it, the cash-ins sent and cash-outs received, the expenses paid
 * from it, the owner's moves, = what it should hold. Drawn on Cash count's wallet card, at a closing's second step and
 * on the cash count's slip.
 * @var array $rpos_wl Wallet_store::lines()
 * @var array $rpos_ww the wallet
 * @var callable(int): string $money
 * @var callable(string): string|null $time the count's time as the shop shows it
 */
$rpos_wtype = (string) $rpos_ww['payment_type'];
$rpos_wrow = static fn (string $op, string $label, string $value, string $class = ''): string => '<tr' . ($class !== '' ? ' class="' . $class . '"' : '') . '><th scope="row">'
    . ($op !== '' ? '<span class="rpos-cashup-op" aria-hidden="true">' . $op . '</span> ' : '') . $label . '</th><td>' . rpos_e($value) . '</td></tr>';
$rpos_wcount = $rpos_wl['count'];
$rpos_wfrom = $rpos_wcount === null ? '' : (isset($time) ? $time((string) $rpos_wcount['counted_at']) : '');
?>
<table role="presentation" class="rpos-cashup-sum rpos-ew-lines-table">
    <tbody>
        <?php echo $rpos_wrow('', rpos_t('rpos_ewallet_line_opening', $rpos_wfrom), $money($rpos_wl['opening'])); ?>
        <?php if ((int) $rpos_ww['takes_sales'] === 1) : ?>
            <?php echo $rpos_wrow('+', rpos_t('rpos_ewallet_line_sales', $rpos_wtype), $money($rpos_wl['sales'])); ?>
            <?php echo $rpos_wrow('&minus;', rpos_t('rpos_ewallet_line_refunds', $rpos_wtype), $money(abs($rpos_wl['refunds']))); ?>
        <?php endif; ?>
        <?php echo $rpos_wrow('+', rpos_t('rpos_ewallet_line_fees', $rpos_wtype), $money($rpos_wl['fees'])); ?>
        <?php echo $rpos_wrow('&minus;', rpos_t('rpos_ewallet_line_cash_in', (string) $rpos_wl['cash_in_n']), $money($rpos_wl['cash_in'])); ?>
        <?php echo $rpos_wrow('+', rpos_t('rpos_ewallet_line_cash_out', (string) $rpos_wl['cash_out_n']), $money($rpos_wl['cash_out'])); ?>
        <?php echo $rpos_wrow('&minus;', rpos_t('rpos_ewallet_line_expenses', $rpos_wtype, (string) $rpos_wl['expenses_n']), $money($rpos_wl['expenses'])); ?>
        <?php echo $rpos_wrow('&plusmn;', rpos_t('rpos_ewallet_line_moved'), ($rpos_wl['moved'] > 0 ? '+' : ($rpos_wl['moved'] < 0 ? '-' : '')) . $money(abs($rpos_wl['moved']))); ?>
        <?php echo $rpos_wrow('=', rpos_t('rpos_ewallet_line_expected', $rpos_wtype), $money($rpos_wl['expected']), 'rpos-cashup-expected'); ?>
    </tbody>
</table>
