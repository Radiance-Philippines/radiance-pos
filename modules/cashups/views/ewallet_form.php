<?php
/*
 * "Cash-in / Cash-out" (#212; the owner's dialog 2026-11-02: from Cash count and from a register button, one dialog in
 * two steps): 1 Amount: Cash-in or Cash-out (a segmented pair), the wallet (a choice only with several), the amount, the
 * fee from the wallet's table (editable when the wallet allows it; a change is logged), for a cash-out how the fee is
 * paid; then plainly what to collect, send and invoice, and whether the wallet (cash-in) or the drawer (cash-out) should
 * hold enough (a warning, never a block: the app may know less than the phone). 2 Send and reference: what to do in the
 * wallet's app, the reference no. (required; one already used on this wallet is refused) and the customer's last 4
 * digits (optional; nothing more is kept, Data Privacy Act). The footer's buttons are this step's
 * (data-rpos-dialog-buttons, public/js/rpos-dialog.js): Next; Back and "Save and print invoice".
 * @var string $step amount | send
 * @var list<array> $wallets
 * @var array|null $wallet
 * @var string $kind cash_in | cash_out
 * @var array|null $open the drawer's open shift
 * @var array<string, array{0: string, 1: list<string>}> $errors
 */
$rpos_action = rpos_url('cashups/ewallet');
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? '<p class="rpos-cashup-field-error" role="alert">' . rpos_e(Office_rules::message($errors[$field])) . '</p>' : '';
$rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
$rpos_ready = $wallet !== null && $open !== null;
$rpos_buttons = !$rpos_ready ? [] : ($step === 'amount'
    ? [['id' => 'next', 'label' => \Radiance\Lang::line('rpos_ewallet_next'), 'icon' => 'chevron-right', 'css' => 'btn btn-primary']]
    : [['id' => 'back', 'label' => \Radiance\Lang::line('rpos_ewallet_back'), 'icon' => 'chevron-left', 'css' => 'btn btn-default'],
       ['id' => 'submit', 'label' => \Radiance\Lang::line('rpos_ewallet_save_print'), 'icon' => 'print', 'css' => 'btn btn-primary']]);
$rpos_last4 = $wallet !== null && (string) $wallet['number_last4'] !== '' ? ' (••• ' . (string) $wallet['number_last4'] . ')' : '';
$rpos_name = $wallet !== null ? (string) $wallet['name'] : '';
$rpos_type = $wallet !== null ? (string) $wallet['payment_type'] : 'GCash';
?>
<div id="rpos_ewallet_wrap" class="rpos-office-form rpos-ew-dialog" data-rpos-dialog-default="<?php echo $step === 'amount' ? 'next' : 'submit'; ?>">
    <div hidden data-rpos-dialog-buttons="<?php echo rpos_e((string) json_encode($rpos_buttons)); ?>"></div>
    <ol class="rpos-ew-steps" aria-label="<?php echo rpos_t('rpos_ewallet_steps'); ?>">
        <li class="<?php echo $step === 'amount' ? 'is-on' : 'is-done'; ?>"<?php echo $step === 'amount' ? ' aria-current="step"' : ''; ?>><span class="rpos-ew-step-n" aria-hidden="true"><?php echo $step === 'amount' ? '1' : rpos_icon('check'); ?></span><?php echo rpos_t('rpos_ewallet_step_amount'); ?></li>
        <li class="<?php echo $step === 'send' ? 'is-on' : ''; ?>"<?php echo $step === 'send' ? ' aria-current="step"' : ''; ?>><span class="rpos-ew-step-n" aria-hidden="true">2</span><?php echo rpos_t('rpos_ewallet_step_send'); ?></li>
    </ol>
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <?php if ($wallet === null) : ?>
        <p class="rpos-ew-empty"><?php echo rpos_icon('wallet'); ?><span><?php echo rpos_t('rpos_ewallet_no_wallet'); ?></span></p>
    <?php elseif ($open === null) : ?>
        <div class="rpos-ew-empty">
            <?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_ewallet_open_first'); ?></span>
            <a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups')); ?>"><?php echo rpos_icon('lock-open'); ?><?php echo rpos_t('rpos_ewallet_open_first_go'); ?></a>
        </div>
    <?php else : ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos_ewallet_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos_ewallet_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <input type="hidden" name="step" value="<?php echo rpos_e($step); ?>">
        <input type="hidden" name="kind_was" value="<?php echo rpos_e($kind); ?>">
        <input type="hidden" name="wallet_was" value="<?php echo (int) $wallet['wallet_id']; ?>">
        <?php if ($step === 'amount') : ?>
            <div class="rpos-ew-kind">
                <div class="rpos-seg" role="radiogroup" aria-label="<?php echo rpos_t('rpos_ewallet_kind'); ?>">
                    <?php foreach (['cash_in' => 'arrow-down', 'cash_out' => 'arrow-up'] as $rpos_k => $rpos_icon_name) : ?>
                        <?php if (!Wallet_store::offers($wallet, $rpos_k)) { continue; } ?>
                        <label class="rpos-seg-option">
                            <input type="radio" name="kind" value="<?php echo $rpos_k; ?>"<?php echo $kind === $rpos_k ? ' checked' : ''; ?>
                                   hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="change" hx-target="#rpos_ewallet_wrap" hx-swap="outerHTML" hx-vals='{"rpos_action": "change"}'>
                            <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_k); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if (count($wallets) > 1) : ?>
                <label for="rpos_ew_wallet" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_wallet'); ?></label>
                <select name="wallet_id" id="rpos_ew_wallet" class="tw-input rpos-ew-select" hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="change" hx-target="#rpos_ewallet_wrap" hx-swap="outerHTML" hx-vals='{"rpos_action": "change"}'>
                    <?php foreach ($wallets as $rpos_w) : ?>
                        <option value="<?php echo (int) $rpos_w['wallet_id']; ?>"<?php echo (int) $rpos_w['wallet_id'] === (int) $wallet['wallet_id'] ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_w['name'] . ((string) $rpos_w['number_last4'] !== '' ? ' ••• ' . $rpos_w['number_last4'] : '')); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php else : ?>
                <input type="hidden" name="wallet_id" value="<?php echo (int) $wallet['wallet_id']; ?>">
            <?php endif; ?>
            <p class="rpos-ew-lead"><?php echo rpos_t($kind === 'cash_in' ? 'rpos_ewallet_lead_in' : 'rpos_ewallet_lead_out', $rpos_name . $rpos_last4); ?></p>

            <label for="rpos_ew_amount" class="rpos-cashup-amount-label"><?php echo rpos_t($kind === 'cash_in' ? 'rpos_ewallet_amount_in' : 'rpos_ewallet_amount_out'); ?></label>
            <div class="rpos-cashup-amount-field<?php echo isset($errors['amount']) ? ' has-error' : ''; ?>">
                <?php echo $currency_after ? '' : $rpos_addon; ?>
                <input type="text" name="amount" id="rpos_ew_amount" value="<?php echo rpos_e($amount_text); ?>" class="tw-input rpos-cashup-amount-input" inputmode="decimal" enterkeyhint="next" autocomplete="off" placeholder="0.00"
                       hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="input changed delay:300ms" hx-target="#rpos-ew-summary" hx-swap="outerHTML" hx-vals='{"rpos_refresh": "1"}' hx-sync="closest form:replace">
                <?php echo $currency_after ? $rpos_addon : ''; ?>
            </div>
            <?php echo $rpos_err('amount'); ?>

            <?php require __DIR__ . '/ewallet_fee.php'; ?>
            <?php echo $rpos_err('fee'); ?>

            <?php if ($kind === 'cash_out') : ?>
                <p class="rpos-cashup-amount-label" id="rpos_ew_fee_paid_label"><?php echo rpos_t('rpos_ewallet_fee_paid'); ?></p>
                <div class="rpos-seg rpos-ew-fee-paid" role="radiogroup" aria-labelledby="rpos_ew_fee_paid_label">
                    <?php foreach ([Wallet_store::FEE_WALLET => ['smartphone', 'rpos_ewallet_fee_paid_wallet'], Wallet_store::FEE_CASH => ['banknote', 'rpos_ewallet_fee_paid_cash']] as $rpos_v => [$rpos_icon_name, $rpos_label]) : ?>
                        <label class="rpos-seg-option">
                            <input type="radio" name="fee_paid" value="<?php echo $rpos_v; ?>"<?php echo $fee_paid === $rpos_v ? ' checked' : ''; ?>
                                   hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="change" hx-target="#rpos-ew-summary" hx-swap="outerHTML" hx-vals='{"rpos_refresh": "1"}'>
                            <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t($rpos_label, $rpos_type); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php else : ?>
                <input type="hidden" name="fee_paid" value="<?php echo Wallet_store::FEE_CASH; ?>">
            <?php endif; ?>

            <?php require __DIR__ . '/ewallet_summary.php'; ?>
        <?php else : ?>
            <?php foreach (['wallet_id' => (string) (int) $wallet['wallet_id'], 'kind' => $kind, 'amount' => $amount_text, 'fee' => $fee_text, 'fee_for' => $amount_text, 'fee_paid' => $fee_paid] as $rpos_n => $rpos_v) : ?>
                <input type="hidden" name="<?php echo $rpos_n; ?>" value="<?php echo rpos_e($rpos_v); ?>">
            <?php endforeach; ?>
            <p class="rpos-ew-recap"><?php echo rpos_icon($kind === 'cash_in' ? 'arrow-down' : 'arrow-up'); ?><b><?php echo rpos_t('rpos_ewallet_kind_' . $kind); ?> · <?php echo rpos_e($money($amount)); ?></b>
                <span><?php echo rpos_t('rpos_ewallet_recap_fee', $money($fee), $rpos_name); ?></span></p>
            <ol class="rpos-ew-howto">
                <?php if ($kind === 'cash_in') : ?>
                    <li><?php echo rpos_t('rpos_ewallet_howto_in_1', $money($collect)); ?></li>
                    <li><?php echo rpos_t('rpos_ewallet_howto_in_2', $rpos_type, $money($amount)); ?></li>
                    <li><?php echo rpos_t('rpos_ewallet_howto_in_3', $rpos_type); ?></li>
                <?php else : ?>
                    <li><?php echo rpos_t('rpos_ewallet_howto_out_1', $money($customer_sends), $rpos_name . $rpos_last4); ?></li>
                    <li><?php echo rpos_t('rpos_ewallet_howto_out_2', $rpos_type); ?></li>
                    <li><?php echo rpos_t($collect > 0 ? 'rpos_ewallet_howto_out_3_fee' : 'rpos_ewallet_howto_out_3', $money($amount), $money($collect)); ?></li>
                <?php endif; ?>
            </ol>
            <label for="rpos_ew_reference" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_reference'); ?></label>
            <input type="text" name="reference" id="rpos_ew_reference" value="<?php echo rpos_e($reference_text); ?>" class="tw-input rpos-ew-reference<?php echo isset($errors['reference']) ? ' has-error' : ''; ?>"
                   inputmode="numeric" autocomplete="off" spellcheck="false" maxlength="60" aria-describedby="rpos_ew_reference_note" placeholder="0000 000 000 000">
            <p class="rpos-cashup-amount-note" id="rpos_ew_reference_note"><?php echo rpos_t('rpos_ewallet_reference_note', $rpos_type, $rpos_name); ?></p>
            <?php echo $rpos_err('reference'); ?>
            <label for="rpos_ew_last4" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_last4'); ?></label>
            <div class="rpos-ew-last4">
                <span aria-hidden="true">09•• ••• </span>
                <input type="text" name="customer_last4" id="rpos_ew_last4" value="<?php echo rpos_e($last4); ?>" class="tw-input<?php echo isset($errors['customer_last4']) ? ' has-error' : ''; ?>" inputmode="numeric" maxlength="4"
                       autocomplete="off" placeholder="0000" aria-describedby="rpos_ew_last4_note">
            </div>
            <p class="rpos-cashup-amount-note" id="rpos_ew_last4_note"><?php echo rpos_t('rpos_ewallet_last4_note'); ?></p>
            <?php echo $rpos_err('customer_last4'); ?>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</div>
