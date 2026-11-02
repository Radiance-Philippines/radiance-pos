<?php
/*
 * "Cash-in / Cash-out" saved (#212): what was recorded, the fee's invoice to print (the register's own receipt page, as
 * a just-completed sale: it prints once it opens) and, when the wallet wants it, the customer's service slip (not an
 * invoice). The footer's one button closes it.
 * @var array|null $entry Wallet_store::entry()
 * @var int|null $sale_id the fee's sale, null for a ₱0.00 fee
 */
$rpos_buttons = [['id' => 'close', 'label' => \Radiance\Lang::line('rpos_ewallet_close'), 'icon' => 'ok', 'css' => 'btn btn-primary']];
$rpos_invoice = $entry !== null && $entry['invoice_no'] !== null ? str_pad((string) $entry['invoice_no'], 9, '0', STR_PAD_LEFT) : ($sale_id !== null ? 'POS ' . (int) $sale_id : '');
?>
<div id="rpos_ewallet_wrap" class="rpos-office-form rpos-ew-dialog rpos-ew-done" data-rpos-dialog-default="close">
    <div hidden data-rpos-dialog-buttons="<?php echo rpos_e((string) json_encode($rpos_buttons)); ?>"></div>
    <p class="rpos-ew-done-mark" role="status"><?php echo rpos_icon('circle-check'); ?><b><?php echo rpos_t($kind === 'cash_in' ? 'rpos_ewallet_done_in' : 'rpos_ewallet_done_out', $money($amount), (string) $wallet['name']); ?></b></p>
    <dl class="rpos-ew-sum">
        <div><dt><?php echo rpos_t('rpos_ewallet_reference'); ?></dt><dd><?php echo rpos_e((string) ($entry['reference'] ?? '')); ?></dd></div>
        <div><dt><?php echo rpos_t('rpos_ewallet_fee'); ?></dt><dd><?php echo rpos_e($money((int) ($entry['fee'] ?? 0))); ?></dd></div>
        <?php if ($rpos_invoice !== '') : ?>
            <div><dt><?php echo rpos_t('rpos_ewallet_invoice'); ?></dt><dd><?php echo rpos_e($rpos_invoice); ?></dd></div>
        <?php endif; ?>
    </dl>
    <div class="rpos-ew-done-actions">
        <?php if ($sale_id !== null) : ?>
            <a class="tw-btn tw-btn-primary" href="<?php echo rpos_e(rpos_url('sales/receipt/' . (int) $sale_id)); ?>" target="_blank" rel="noopener" id="rpos-ew-print-invoice"><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_ewallet_print_invoice'); ?></a>
        <?php endif; ?>
        <?php if ($entry !== null && (int) ($wallet['service_slip'] ?? 1) === 1) : ?>
            <a class="tw-btn tw-btn-default" href="<?php echo rpos_e(rpos_url('cashups/ewallet_slip/' . (int) $entry['entry_id'])); ?>" target="_blank" rel="noopener" id="rpos-ew-print-slip"><?php echo rpos_icon('receipt-text'); ?><?php echo rpos_t('rpos_ewallet_print_slip'); ?></a>
        <?php endif; ?>
        <button type="button" class="tw-btn tw-btn-default" hx-get="<?php echo rpos_e(rpos_url('cashups/ewallet?kind=' . $kind . '&wallet=' . (int) $wallet['wallet_id'])); ?>" hx-target="#rpos-dialog-message" hx-swap="innerHTML"><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_ewallet_another'); ?></button>
    </div>
    <?php if ($sale_id !== null) : ?>
        <p class="rpos-cashup-amount-note"><?php echo rpos_t('rpos_ewallet_done_note'); ?></p>
    <?php endif; ?>
</div>
