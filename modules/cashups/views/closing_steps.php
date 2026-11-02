<?php
/*
 * "Verify the closing cash — Shift n" in three steps (#212; the owner's dialog 2026-11-02: the study's closing in steps)
 * once the drawer's branch has an e-wallet and the shop's switch is on: 1 Cash (the count, the total or bill by bill,
 * and what the drawer should hold, worked out as it is typed), 2 the wallets (the balance each app shows now, against
 * what it should hold, line by line: it takes the place of #166's "GCash received"), 3 Check (both verdicts, the
 * drawer's lines with the cash-in and cash-out line, and a remark only when one is off). One form: each step is shown
 * in turn (the others are kept, hidden), Back and Next go through the server (cashups/close_shift/{id}, rpos_action
 * back / next / submit), which checks the step before the next one. Without a wallet the closing is views/closing.php.
 * @var array|null $cashup
 * @var int $shift
 * @var bool $still_open
 * @var array|null $parts Cashups::closing_parts()
 * @var string $total_text
 * @var string $remark
 * @var string $opened
 * @var string $opened_by
 * @var string $opening
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var string $currency_symbol
 * @var bool $currency_after
 */
$rpos_error = static fn (string $field): string => isset($errors[$field])
    ? '<p class="rpos-cashup-field-error" role="alert">' . rpos_e(Office_rules::message($errors[$field])) . '</p>' : '';
$rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
$rpos_locked = $parts !== null && $parts['locked'];
$rpos_step = $parts['step'] ?? 'cash';
$rpos_order = ['cash', 'wallets', 'check'];
$rpos_at = (int) array_search($rpos_step, $rpos_order, true);
$rpos_buttons = $rpos_step === 'cash'
    ? [['id' => 'next', 'label' => \Radiance\Lang::line('rpos_ewallet_next'), 'icon' => 'chevron-right', 'css' => 'btn btn-primary']]
    : [['id' => 'back', 'label' => \Radiance\Lang::line('rpos_ewallet_back'), 'icon' => 'chevron-left', 'css' => 'btn btn-default'],
       $rpos_step === 'check' ? ['id' => 'submit', 'label' => \Radiance\Lang::line('rpos_cashups_verify'), 'icon' => 'ok', 'css' => 'btn btn-primary']
           : ['id' => 'next', 'label' => \Radiance\Lang::line('rpos_ewallet_next'), 'icon' => 'chevron-right', 'css' => 'btn btn-primary']];
$rpos_wallet_word = count($parts['wallets'] ?? []) === 1 ? (string) reset($parts['wallets'])['wallet']['payment_type'] : \Radiance\Lang::line('rpos_ewallet_step_wallets');
$rpos_verdict = static function (?int $off, callable $money): string {
    if ($off === null) {
        return '<span class="rpos-cashup-chip rpos-cashup-chip-none">—</span>';
    }

    return '<span class="rpos-cashup-chip rpos-cashup-chip-' . ($off < 0 ? 'short' : ($off > 0 ? 'over' : 'even')) . '">'
        . ($off === 0 ? rpos_t('rpos_cashups_badge_even') : ($off < 0 ? rpos_t('rpos_cashups_badge_short') : rpos_t('rpos_cashups_badge_over')) . ' ' . rpos_e($money(abs($off)))) . '</span>';
};
?>
<div id="cashups_closing_wrap" class="rpos-office-form rpos-cashup-shift-form rpos-ew-closing" data-rpos-dialog-default="<?php echo $rpos_step === 'check' ? 'submit' : 'next'; ?>">
    <div hidden data-rpos-dialog-buttons="<?php echo rpos_e((string) json_encode($rpos_buttons)); ?>"></div>
    <p class="rpos-cashup-shift-form-title"><?php echo rpos_t('rpos_cashups_shift', (string) $shift); ?></p>
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <?php if ($cashup !== null && $still_open && $parts !== null) : ?>
    <ol class="rpos-ew-steps" aria-label="<?php echo rpos_t('rpos_ewallet_steps'); ?>">
        <?php foreach ($rpos_order as $rpos_i => $rpos_s) : ?>
            <li class="<?php echo $rpos_i === $rpos_at ? 'is-on' : ($rpos_i < $rpos_at ? 'is-done' : ''); ?>"<?php echo $rpos_i === $rpos_at ? ' aria-current="step"' : ''; ?>>
                <span class="rpos-ew-step-n" aria-hidden="true"><?php echo $rpos_i < $rpos_at ? rpos_icon('check') : (string) ($rpos_i + 1); ?></span><?php echo $rpos_s === 'wallets' ? rpos_e($rpos_wallet_word) : rpos_t('rpos_ewallet_step_' . $rpos_s); ?>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php $rpos_action = rpos_url('cashups/close_shift/' . (int) $cashup['cashup_id']); ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="cashups_closing_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#cashups_closing_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form
          data-rpos-cashup-close="<?php echo rpos_e(rpos_url('cashups/closing_figures/' . (int) $cashup['cashup_id'])); ?>">
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <input type="hidden" name="step" value="<?php echo rpos_e($rpos_step); ?>">

        <section class="rpos-ew-step" data-rpos-ew-step="cash"<?php echo $rpos_step === 'cash' ? '' : ' hidden'; ?>>
            <p class="rpos-cashup-shift-form-lead"><?php echo rpos_t('rpos_cashups_closing_help'); ?></p>
            <p class="rpos-cashup-shift-form-who"><?php echo rpos_t('cashups_open_amount_cash'); ?> <b><?php echo rpos_e($opening); ?></b> · <?php echo rpos_e($opened . ($opened_by !== '' ? ' · ' . $opened_by : '')); ?></p>
            <label for="closed_amount_cash" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_counted'); ?></label>
            <div class="rpos-cashup-amount-field<?php echo isset($errors['closed_amount_cash']) ? ' has-error' : ''; ?>">
                <?php echo $currency_after ? '' : $rpos_addon; ?>
                <input type="text" name="closed_amount_cash" id="closed_amount_cash" value="<?php echo rpos_e($total_text); ?>" class="tw-input rpos-cashup-amount-input"
                       inputmode="decimal" enterkeyhint="next" autocomplete="off" placeholder="0.00" data-rpos-cashup-total<?php echo $rpos_locked ? ' readonly="readonly"' : ''; ?>>
                <?php echo $currency_after ? $rpos_addon : ''; ?>
            </div>
            <p class="rpos-cashup-counted-note" data-rpos-cashup-locked-note<?php echo $rpos_locked ? '' : ' hidden'; ?>><?php echo rpos_t('rpos_cashups_from_count'); ?></p>
            <?php echo $rpos_error('closed_amount_cash'); ?>
            <?php
            $pieces = $parts['typed'];
            $lines = $parts['lines'];
            $count_total = $parts['count_total'];
            require __DIR__ . '/denominations.php';
            ?>
            <?php if ($rpos_step === 'cash') : /* the figures once on the page (the check step shows them there) */ ?>
            <div class="rpos-cashup-reconcile rpos-cashup-reconcile-shift">
                <h4 class="rpos-cashup-reconcile-title"><?php echo rpos_t('rpos_cashups_reconcile_title'); ?></h4>
                <?php echo $parts['figures_html']; ?>
            </div>
            <?php endif; ?>
        </section>

        <section class="rpos-ew-step" data-rpos-ew-step="wallets"<?php echo $rpos_step === 'wallets' ? '' : ' hidden'; ?>>
            <?php foreach ($parts['wallets'] as $rpos_wid => $rpos_c) : ?>
                <?php $rpos_ww = $rpos_c['wallet']; ?>
                <label for="wallet_counted_<?php echo (int) $rpos_wid; ?>" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_balance_now', (string) $rpos_ww['payment_type']); ?></label>
                <div class="rpos-cashup-amount-field<?php echo isset($errors['wallet_' . $rpos_wid]) ? ' has-error' : ''; ?>">
                    <?php echo $currency_after ? '' : $rpos_addon; ?>
                    <input type="text" name="wallet_counted[<?php echo (int) $rpos_wid; ?>]" id="wallet_counted_<?php echo (int) $rpos_wid; ?>" value="<?php echo rpos_e($rpos_c['text']); ?>" class="tw-input rpos-cashup-amount-input"
                           inputmode="decimal" enterkeyhint="next" autocomplete="off" placeholder="0.00" data-rpos-ew-counted>
                    <?php echo $currency_after ? $rpos_addon : ''; ?>
                </div>
                <p class="rpos-cashup-amount-note"><?php echo rpos_t('rpos_ewallet_balance_help', (string) $rpos_ww['name'] . ((string) $rpos_ww['number_last4'] !== '' ? ' (••• ' . $rpos_ww['number_last4'] . ')' : ''), (string) $rpos_ww['payment_type']); ?></p>
                <?php echo $rpos_error('wallet_' . $rpos_wid); ?>
            <?php endforeach; ?>
            <?php require __DIR__ . '/closing_wallets.php'; ?>
        </section>

        <section class="rpos-ew-step" data-rpos-ew-step="check"<?php echo $rpos_step === 'check' ? '' : ' hidden'; ?>>
            <?php $rpos_so = $parts['figures']['short_over'] ?? null; ?>
            <ul class="rpos-ew-verdicts">
                <li><span><?php echo rpos_icon('banknote'); ?><?php echo rpos_t('rpos_ewallet_check_drawer'); ?></span><b><?php echo $parts['counted'] !== null ? rpos_e($money_text($parts['counted'])) : '—'; ?></b><?php echo $rpos_verdict($rpos_so, $money_text); ?></li>
                <?php foreach ($parts['wallets'] as $rpos_c) : ?>
                    <li><span><?php echo rpos_icon('smartphone'); ?><?php echo rpos_t('rpos_ewallet_check_wallet', (string) $rpos_c['wallet']['name']); ?></span><b><?php echo $rpos_c['counted'] !== null ? rpos_e($money_text($rpos_c['counted'])) : '—'; ?></b><?php echo $rpos_verdict($rpos_c['off'], $money_text); ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($rpos_step === 'check') : ?>
                <?php echo $parts['figures_html']; ?>
            <?php endif; ?>
            <?php $rpos_off = ($rpos_so !== null && $rpos_so !== 0) || array_filter($parts['wallets'], static fn (array $c): bool => ($c['off'] ?? 0) !== 0 && $c['off'] !== null) !== []; ?>
            <div class="rpos-cashup-remark<?php echo isset($errors['remark']) ? ' has-error' : ''; ?>"<?php echo $rpos_off || isset($errors['remark']) ? '' : ' hidden'; ?>>
                <label for="remark" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_remark_label'); ?></label>
                <textarea name="remark" id="remark" rows="3" class="tw-input tw-input-sm" maxlength="255"><?php echo "\n" . rpos_e($remark); ?></textarea>
                <?php echo $rpos_error('remark'); ?>
            </div>
        </section>
    </form>
    <?php elseif (!isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_t($cashup === null ? 'cashups_no_cashups_to_display' : 'rpos_cashups_already_closed'); ?></p>
    <?php endif; ?>
</div>
