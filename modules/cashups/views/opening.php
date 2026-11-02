<?php
/*
 * "I-verify ang opening cash - Shift n" (#110): the small form in the slide-over. The opening cash (Panimulang cash),
 * prefilled with the shop's default (Settings > General > Cash count); the dialog's button posts it to
 * cashups/open_shift. Refused while a shift is open (it is said, with which one).
 * @var int $shift the shift this opens
 * @var int|null $blocked the shift still open, null when none
 * @var string $amount_text
 * @var string $default_text
 * @var string $branch_name the branch whose drawer it is (#165, two branches or more), '' for the shop's one drawer
 * @var string $who
 * @var string $when
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var string $currency_symbol
 * @var bool $currency_after
 * @var array $wallets with e-wallets on (#212): each wallet's balance as typed (Cashups_wallets::wallet_counts), [] off
 */
$rpos_action = rpos_url('cashups/open_shift');
$rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
$rpos_error = isset($errors['open_amount_cash']) ? Office_rules::message($errors['open_amount_cash']) : '';
?>
<div id="cashups_opening_wrap" class="rpos-office-form rpos-cashup-shift-form" data-rpos-dialog-default="submit">
    <p class="rpos-cashup-shift-form-title"><?php echo rpos_t('rpos_cashups_shift', (string) $shift); ?><?php echo ($branch_name ?? '') !== '' ? ' · ' . rpos_e($branch_name) : ''; ?></p>
    <?php if ($blocked !== null) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_t('rpos_cashups_already_open', (string) $blocked); ?></p>
    <?php else : ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="cashups_opening_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#cashups_opening_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <p class="rpos-cashup-shift-form-lead"><?php echo rpos_t('rpos_cashups_opening_help'); ?></p>
        <p class="rpos-cashup-shift-form-who"><?php echo rpos_e($who . ($who !== '' ? ' · ' : '') . $when); ?></p>
        <label for="open_amount_cash" class="rpos-cashup-amount-label"><?php echo rpos_t('cashups_open_amount_cash'); ?></label>
        <div class="rpos-cashup-amount-field<?php echo $rpos_error !== '' ? ' has-error' : ''; ?>">
            <?php echo $currency_after ? '' : $rpos_addon; ?>
            <input type="text" name="open_amount_cash" id="open_amount_cash" value="<?php echo rpos_e($amount_text); ?>" class="tw-input rpos-cashup-amount-input"
                   inputmode="decimal" enterkeyhint="done" autocomplete="off" placeholder="0.00" required aria-required="true" aria-describedby="open_amount_cash_note"<?php echo $rpos_error !== '' ? ' aria-invalid="true"' : ''; ?>>
            <?php echo $currency_after ? $rpos_addon : ''; ?>
        </div>
        <p class="rpos-cashup-amount-note" id="open_amount_cash_note"><?php echo $default_text !== '' ? rpos_t('rpos_cashups_open_default_note', $default_text) : rpos_t('rpos_cashups_open_no_default'); ?></p>
        <?php if ($rpos_error !== '') : ?>
            <p class="rpos-cashup-field-error" role="alert"><?php echo rpos_e($rpos_error); ?></p>
        <?php endif; ?>
<?php if (!empty($wallets)) : /* #212: each wallet's balance from its app, at every opening */ ?>
<?php require __DIR__ . '/opening_wallets.php'; ?>
<?php endif; ?>
    </form>
    <?php endif; ?>
</div>
