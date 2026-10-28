<?php
/*
 * "I-verify ang closing cash - Shift n" (#110): the small form in the slide-over. The cash counted, as one total or
 * bill by bill and coin by coin (views/denominations.php: its sum fills the total), then what the drawer should hold
 * and SHORT / OVER, worked out on the server as it is typed (cashups/closing_figures; never typed), and a remark only
 * when the drawer is short or over. The dialog's button posts it to cashups/close_shift/{id}.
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
$rpos_off = $parts !== null && in_array($parts['state'], ['short', 'over'], true);
?>
<div id="cashups_closing_wrap" class="rpos-office-form rpos-cashup-shift-form" data-rpos-dialog-default="submit">
    <p class="rpos-cashup-shift-form-title"><?php echo rpos_t('rpos_cashups_shift', (string) $shift); ?></p>
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <?php if ($cashup !== null && $still_open && $parts !== null) : ?>
    <?php $rpos_action = rpos_url('cashups/close_shift/' . (int) $cashup['cashup_id']); ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="cashups_closing_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#cashups_closing_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form
          data-rpos-cashup-close="<?php echo rpos_e(rpos_url('cashups/closing_figures/' . (int) $cashup['cashup_id'])); ?>">
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <p class="rpos-cashup-shift-form-lead"><?php echo rpos_t('rpos_cashups_closing_help'); ?></p>
        <p class="rpos-cashup-shift-form-who"><?php echo rpos_t('cashups_open_amount_cash'); ?> <b><?php echo rpos_e($opening); ?></b> · <?php echo rpos_e($opened . ($opened_by !== '' ? ' · ' . $opened_by : '')); ?></p>

        <label for="closed_amount_cash" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_counted'); ?></label>
        <div class="rpos-cashup-amount-field<?php echo isset($errors['closed_amount_cash']) ? ' has-error' : ''; ?>">
            <?php echo $currency_after ? '' : $rpos_addon; ?>
            <input type="text" name="closed_amount_cash" id="closed_amount_cash" value="<?php echo rpos_e($total_text); ?>" class="tw-input rpos-cashup-amount-input"
                   inputmode="decimal" enterkeyhint="done" autocomplete="off" placeholder="0.00" data-rpos-cashup-total<?php echo $rpos_locked ? ' readonly="readonly"' : ''; ?>>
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

        <?php if (!empty($parts['gcash_asked'])) : ?>
            <?php /* GCash as read from the GCash app (#166): checked like the drawer */ ?>
            <label for="gcash_counted" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_gcash_counted'); ?></label>
            <p class="rpos-cashup-counted-note"><?php echo rpos_t('rpos_cashups_gcash_help'); ?></p>
            <div class="rpos-cashup-amount-field<?php echo isset($errors['gcash_counted']) ? ' has-error' : ''; ?>">
                <?php echo $currency_after ? '' : $rpos_addon; ?>
                <input type="text" name="gcash_counted" id="gcash_counted" value="<?php echo rpos_e((string) ($parts['gcash_text'] ?? '')); ?>" class="tw-input rpos-cashup-amount-input"
                       inputmode="decimal" enterkeyhint="done" autocomplete="off" placeholder="0.00" data-rpos-cashup-gcash>
                <?php echo $currency_after ? $rpos_addon : ''; ?>
            </div>
            <?php echo $rpos_error('gcash_counted'); ?>
        <?php endif; ?>

        <div class="rpos-cashup-reconcile rpos-cashup-reconcile-shift">
            <h4 class="rpos-cashup-reconcile-title"><?php echo rpos_t('rpos_cashups_reconcile_title'); ?></h4>
            <?php echo $parts['figures_html']; ?>
        </div>

        <div class="rpos-cashup-remark<?php echo isset($errors['remark']) ? ' has-error' : ''; ?>" data-rpos-cashup-remark<?php echo $rpos_off || isset($errors['remark']) ? '' : ' hidden'; ?>>
            <label for="remark" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_remark'); ?></label>
            <textarea name="remark" id="remark" rows="3" class="tw-input tw-input-sm" maxlength="255"><?php echo "\n" . rpos_e($remark); ?></textarea>
            <?php echo $rpos_error('remark'); ?>
        </div>
    </form>
    <?php elseif (!isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_t($cashup === null ? 'cashups_no_cashups_to_display' : 'rpos_cashups_already_closed'); ?></p>
    <?php endif; ?>
</div>
