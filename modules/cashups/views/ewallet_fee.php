<?php
/*
 * The fee of "Cash-in / Cash-out" (#212, views/ewallet_form.php): filled in from the wallet's fee table as the amount is
 * typed (fee_for: the amount it was worked out for, so a fee the cashier typed is kept), editable when the wallet
 * allows it (a change is in the activity log). $oob: sent again out of band while it follows the table.
 */
$rpos_service = $service;
$rpos_rule = $rpos_service['mode'] === 'step'
    ? \Radiance\Lang::line('rpos_ewallet_fee_rule_step', $money((int) $rpos_service['step_fee']), $money((int) $rpos_service['step_per']))
    : \Radiance\Lang::line('rpos_ewallet_fee_rule_percent', $percent((int) $rpos_service['percent']), $money((int) $rpos_service['minimum']));
$rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
?>
<div id="rpos-ew-fee-field" class="rpos-ew-fee"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <input type="hidden" name="fee_for" value="<?php echo rpos_e($amount_text); ?>">
    <label for="rpos_ew_fee" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_fee'); ?></label>
    <div class="rpos-cashup-amount-field">
        <?php echo $currency_after ? '' : $rpos_addon; ?>
        <input type="text" name="fee" id="rpos_ew_fee" value="<?php echo rpos_e($fee_text); ?>" class="tw-input rpos-cashup-amount-input" inputmode="decimal" autocomplete="off" placeholder="0.00" aria-describedby="rpos_ew_fee_note"
               <?php echo $editable ? '' : 'readonly="readonly" '; ?>hx-post="<?php echo rpos_e(rpos_url('cashups/ewallet')); ?>" hx-trigger="input changed delay:300ms" hx-target="#rpos-ew-summary" hx-swap="outerHTML" hx-vals='{"rpos_refresh": "1"}' hx-sync="closest form:replace">
        <?php echo $currency_after ? $rpos_addon : ''; ?>
    </div>
    <p class="rpos-cashup-amount-note" id="rpos_ew_fee_note"><?php echo rpos_e(\Radiance\Lang::line('rpos_ewallet_fee_note', $rpos_rule, (string) ($wallet['name'] ?? ''))); ?>
        <?php echo rpos_t($editable ? 'rpos_ewallet_fee_editable' : 'rpos_ewallet_fee_fixed'); ?></p>
</div>
