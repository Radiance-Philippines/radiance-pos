<?php
/*
 * Move money (#212; the owner's dialog: the owner or an admin only): a top-up from this drawer (the cash taken and the
 * amount added: the difference is the fund-in fee, in the E-wallet report only), a top-up from outside, a transfer out
 * (to the bank or the owner), wallet to drawer, and an adjustment with its reason (GCash's own fee, tax withheld under
 * RR 16-2023, a correction). A move of the drawer needs its shift open. The dialog's Save posts it.
 * @var list<array> $wallets
 * @var array|null $wallet
 * @var array<string, string> $values
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var array|null $open
 * @var int $wallet_now
 */
$rpos_action = rpos_url('cashups/ewallet_move');
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? '<p class="rpos-cashup-field-error" role="alert">' . rpos_e(Office_rules::message($errors[$field])) . '</p>' : '';
$rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
$rpos_money_field = static fn (string $name, string $value, bool $error) => '<div class="rpos-cashup-amount-field' . ($error ? ' has-error' : '') . '">' . ($currency_after ? '' : $rpos_addon)
    . '<input type="text" name="' . $name . '" id="rpos_ew_move_' . $name . '" value="' . rpos_e($value) . '" class="tw-input rpos-cashup-amount-input" inputmode="decimal" autocomplete="off" placeholder="0.00">'
    . ($currency_after ? $rpos_addon : '') . '</div>';
$rpos_kind = $values['kind'];
$rpos_icons = ['top_up_drawer' => 'banknote', 'top_up_outside' => 'landmark', 'transfer_out' => 'send', 'to_drawer' => 'arrow-down', 'adjust' => 'sliders-horizontal'];
?>
<div id="rpos_ewallet_move_wrap" class="rpos-office-form rpos-ew-dialog" data-rpos-dialog-default="submit">
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <?php if ($wallet === null) : ?>
        <p class="rpos-ew-empty"><?php echo rpos_icon('wallet'); ?><span><?php echo rpos_t('rpos_ewallet_no_wallet'); ?></span></p>
    <?php else : ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos_ewallet_move_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos_ewallet_move_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <?php if (count($wallets) > 1) : ?>
            <label for="rpos_ew_move_wallet" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_wallet'); ?></label>
            <select name="wallet_id" id="rpos_ew_move_wallet" class="tw-input rpos-ew-select" hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="change" hx-target="#rpos_ewallet_move_wrap" hx-swap="outerHTML" hx-vals='{"rpos_action": "change"}'>
                <?php foreach ($wallets as $rpos_w) : ?>
                    <option value="<?php echo (int) $rpos_w['wallet_id']; ?>"<?php echo (int) $rpos_w['wallet_id'] === (int) $wallet['wallet_id'] ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_w['name']); ?></option>
                <?php endforeach; ?>
            </select>
        <?php else : ?>
            <input type="hidden" name="wallet_id" value="<?php echo (int) $wallet['wallet_id']; ?>">
        <?php endif; ?>
        <p class="rpos-ew-lead"><?php echo rpos_t('rpos_ewallet_move_lead', (string) $wallet['name'], $money($wallet_now)); ?></p>

        <p class="rpos-cashup-amount-label" id="rpos_ew_move_kind_label"><?php echo rpos_t('rpos_ewallet_move_kind'); ?></p>
        <div class="rpos-ew-move-kinds" role="radiogroup" aria-labelledby="rpos_ew_move_kind_label">
            <?php foreach (Wallet_store::MOVES as $rpos_k) : ?>
                <label class="rpos-ew-move-kind<?php echo $rpos_kind === $rpos_k ? ' is-on' : ''; ?>">
                    <input type="radio" name="kind" value="<?php echo $rpos_k; ?>"<?php echo $rpos_kind === $rpos_k ? ' checked' : ''; ?>
                           hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="change" hx-target="#rpos_ewallet_move_wrap" hx-swap="outerHTML" hx-vals='{"rpos_action": "change"}'>
                    <span><?php echo rpos_icon($rpos_icons[$rpos_k]); ?><b><?php echo rpos_t('rpos_ewallet_move_' . $rpos_k); ?></b><small><?php echo rpos_t('rpos_ewallet_move_' . $rpos_k . '_help'); ?></small></span>
                </label>
            <?php endforeach; ?>
        </div>

        <?php if ($rpos_kind === 'top_up_drawer') : ?>
            <label for="rpos_ew_move_cash" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_move_cash'); ?></label>
            <?php echo $rpos_money_field('cash', $values['cash'], isset($errors['cash'])); ?>
            <?php echo $rpos_err('cash'); ?>
        <?php endif; ?>
        <?php if ($rpos_kind === 'adjust') : ?>
            <div class="rpos-seg" role="radiogroup" aria-label="<?php echo rpos_t('rpos_ewallet_move_direction'); ?>">
                <?php foreach (['plus' => 'plus', 'minus' => 'minus'] as $rpos_d => $rpos_icon_name) : ?>
                    <label class="rpos-seg-option"><input type="radio" name="direction" value="<?php echo $rpos_d; ?>"<?php echo $values['direction'] === $rpos_d ? ' checked' : ''; ?>>
                        <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t('rpos_ewallet_move_' . $rpos_d); ?></span></label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <label for="rpos_ew_move_amount" class="rpos-cashup-amount-label"><?php echo rpos_t($rpos_kind === 'top_up_drawer' ? 'rpos_ewallet_move_added' : 'rpos_ewallet_amount'); ?></label>
        <?php echo $rpos_money_field('amount', $values['amount'], isset($errors['amount'])); ?>
        <?php if ($rpos_kind === 'top_up_drawer') : ?>
            <p class="rpos-cashup-amount-note"><?php echo rpos_t('rpos_ewallet_move_fund_in_note'); ?></p>
        <?php endif; ?>
        <?php echo $rpos_err('amount'); ?>
        <?php if (in_array($rpos_kind, ['top_up_drawer', 'to_drawer'], true) && $open === null) : ?>
            <p class="rpos-ew-enough is-low"><?php echo rpos_icon('circle-alert'); ?><span><?php echo rpos_t('rpos_ewallet_open_first'); ?></span></p>
        <?php endif; ?>

        <label for="rpos_ew_move_reference" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_move_reference'); ?></label>
        <input type="text" name="reference" id="rpos_ew_move_reference" value="<?php echo rpos_e($values['reference']); ?>" class="tw-input" autocomplete="off" maxlength="60">
        <?php echo $rpos_err('reference'); ?>
        <label for="rpos_ew_move_reason" class="rpos-cashup-amount-label"><?php echo rpos_t($rpos_kind === 'adjust' ? 'rpos_ewallet_move_reason_needed' : 'rpos_ewallet_move_reason'); ?></label>
        <textarea name="reason" id="rpos_ew_move_reason" rows="2" maxlength="255" class="tw-input tw-input-sm"><?php echo "\n" . rpos_e($values['reason']); ?></textarea>
        <?php echo $rpos_err('reason'); ?>
    </form>
    <?php endif; ?>
</div>
