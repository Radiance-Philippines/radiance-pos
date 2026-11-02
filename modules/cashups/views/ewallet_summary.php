<?php
/*
 * What "Cash-in / Cash-out" asks of the cashier, in plain words (#212, views/ewallet_form.php): what to collect from the
 * customer, what to send or give, the fee's invoice; then whether the wallet (a cash-in) or the drawer (a cash-out)
 * should hold enough: a warning, never a block (the app may know less than the phone). Drawn again as it is typed.
 */
$rpos_type = (string) ($wallet['payment_type'] ?? 'GCash');
$rpos_fee_wallet = $kind === 'cash_out' && $fee_paid === Wallet_store::FEE_WALLET;
?>
<div id="rpos-ew-summary" class="rpos-ew-summary" aria-live="polite">
    <dl class="rpos-ew-sum">
        <?php if ($kind === 'cash_in') : ?>
            <div><dt><?php echo rpos_icon('banknote'); ?><?php echo rpos_t('rpos_ewallet_collect_cash'); ?></dt><dd><?php echo rpos_e($money($collect)); ?></dd></div>
            <div><dt><?php echo rpos_icon('send'); ?><?php echo rpos_t('rpos_ewallet_send_from', (string) ($wallet['name'] ?? '')); ?></dt><dd><?php echo rpos_e($money($amount)); ?></dd></div>
        <?php else : ?>
            <div><dt><?php echo rpos_icon('smartphone'); ?><?php echo rpos_t('rpos_ewallet_customer_sends', (string) ($wallet['name'] ?? '')); ?></dt><dd><?php echo rpos_e($money($customer_sends)); ?></dd></div>
            <div><dt><?php echo rpos_icon('banknote'); ?><?php echo rpos_t('rpos_ewallet_give_cash'); ?></dt><dd><?php echo rpos_e($money($amount)); ?></dd></div>
            <?php if ($collect > 0) : ?>
                <div><dt><?php echo rpos_icon('banknote'); ?><?php echo rpos_t('rpos_ewallet_collect_fee_cash'); ?></dt><dd><?php echo rpos_e($money($collect)); ?></dd></div>
            <?php endif; ?>
        <?php endif; ?>
        <div class="rpos-ew-sum-invoice"><dt><?php echo rpos_icon('receipt'); ?><?php echo $fee > 0 ? rpos_t($rpos_fee_wallet ? 'rpos_ewallet_invoice_fee_wallet' : 'rpos_ewallet_invoice_fee', $rpos_type) : rpos_t('rpos_ewallet_invoice_none'); ?></dt><dd><?php echo rpos_e($money($fee)); ?></dd></div>
    </dl>
    <?php if ($amount > 0) : ?>
        <p class="rpos-ew-enough<?php echo $enough ? '' : ' is-low'; ?>"><?php echo rpos_icon($enough ? 'circle-check' : 'circle-alert'); ?><span><?php echo $kind === 'cash_in'
            ? rpos_t($enough ? 'rpos_ewallet_enough_wallet' : 'rpos_ewallet_low_wallet', (string) ($wallet['name'] ?? ''), $money($wallet_now))
            : rpos_t($enough ? 'rpos_ewallet_enough_drawer' : 'rpos_ewallet_low_drawer', $money((int) $drawer_now)); ?></span></p>
    <?php endif; ?>
</div>
