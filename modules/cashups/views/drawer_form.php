<?php
/*
 * The drawer's own cash in and out (#249, lib/Cashups_drawer.php), in the slide-over over the register: In or Out, the
 * amount, the reason (a change fund, a pick-up / safe drop, or anything else with a note), Save; then this shift's
 * moves so far, each with its own Void (and its reason) while the shift is open. Without an open shift: open the cash
 * count first. Nothing moves here but the form itself (htmx swaps #rpos_drawer_wrap).
 * @var array|null $open the shift open at this register's drawer
 * @var array{direction: string, amount: string, reason: string, note: string} $values
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var list<array> $moves
 * @var int $total in minus out, not voided
 * @var int $shift its number in the day
 */
$rpos_action = rpos_url('cashups/drawer');
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? '<p class="rpos-cashup-field-error" role="alert">' . rpos_e(Office_rules::message($errors[$field])) . '</p>' : '';
$rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-ewallet.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-drawer.css')); ?>">
<div id="rpos_drawer_wrap" class="rpos-office-form rpos-drawer-dialog" data-rpos-dialog-default="submit">
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <?php if ($open === null) : ?>
        <p class="rpos-ew-empty"><?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_cashups_drawer_open_first'); ?></span></p>
    <?php else : ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos_drawer_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos_drawer_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <p class="rpos-ew-lead"><?php echo rpos_t('rpos_cashups_drawer_lead', (string) $shift); ?></p>
        <div class="rpos-seg" role="radiogroup" aria-label="<?php echo rpos_t('rpos_cashups_drawer_title'); ?>">
            <?php foreach (['in' => 'arrow-down', 'out' => 'arrow-up'] as $rpos_d => $rpos_icon_name) : ?>
                <label class="rpos-seg-option"><input type="radio" name="direction" value="<?php echo $rpos_d; ?>"<?php echo $values['direction'] === $rpos_d ? ' checked' : ''; ?>>
                    <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t(Cash_moves::DIRECTION_LINES[$rpos_d]); ?></span></label>
            <?php endforeach; ?>
        </div>
        <label for="rpos_drawer_amount" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_drawer_amount'); ?></label>
        <div class="rpos-cashup-amount-field<?php echo isset($errors['amount']) ? ' has-error' : ''; ?>"><?php echo $currency_after ? '' : $rpos_addon; ?><input type="text" name="amount" id="rpos_drawer_amount" value="<?php echo rpos_e($values['amount']); ?>" class="tw-input rpos-cashup-amount-input" inputmode="decimal" autocomplete="off" placeholder="0.00"><?php echo $currency_after ? $rpos_addon : ''; ?></div>
        <?php echo $rpos_err('amount'); ?>
        <label for="rpos_drawer_reason" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_drawer_reason'); ?></label>
        <select name="reason" id="rpos_drawer_reason" class="tw-input rpos-ew-select">
            <?php foreach (Cash_moves::REASONS as $rpos_r) : ?>
                <option value="<?php echo $rpos_r; ?>"<?php echo $values['reason'] === $rpos_r ? ' selected' : ''; ?>><?php echo rpos_t(Cash_moves::REASON_LINES[$rpos_r]); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="rpos_drawer_note" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_drawer_note'); ?></label>
        <input type="text" name="note" id="rpos_drawer_note" value="<?php echo rpos_e($values['note']); ?>" class="tw-input" maxlength="255" autocomplete="off">
        <?php echo $rpos_err('note'); ?>
        <div class="rpos-drawer-actions"><button type="submit" class="tw-btn tw-btn-primary" data-rpos-drawer-save><?php echo rpos_icon('check'); ?><?php echo rpos_t('rpos_cashups_drawer_save'); ?></button></div>
    </form>

    <h3 class="rpos-drawer-list-title"><?php echo rpos_t('rpos_cashups_drawer_today'); ?> <b><?php echo rpos_e(($total < 0 ? '-' : '+') . $money(abs($total))); ?></b></h3>
    <?php if ($moves === []) : ?>
        <p class="rpos-drawer-none"><?php echo rpos_t('rpos_cashups_drawer_none'); ?></p>
    <?php else : ?>
        <ul class="rpos-drawer-list">
            <?php foreach (array_reverse($moves) as $rpos_m) : $rpos_id = (int) $rpos_m['move_id']; $rpos_void = $rpos_m['voided_at'] !== null; ?>
                <li class="rpos-drawer-move<?php echo $rpos_void ? ' is-voided' : ''; ?>">
                    <span class="rpos-drawer-move-amount"><?php echo rpos_e(($rpos_m['direction'] === 'in' ? '+' : '-') . $money((int) $rpos_m['amount'])); ?></span>
                    <span class="rpos-drawer-move-what"><?php echo rpos_t(Cash_moves::REASON_LINES[$rpos_m['reason']] ?? 'rpos_cashups_drawer_reason_other'); ?><?php echo (string) $rpos_m['note'] !== '' ? ' · ' . rpos_e((string) $rpos_m['note']) : ''; ?></span>
                    <span class="rpos-drawer-move-who"><?php echo rpos_e(date('h:i A', strtotime((string) $rpos_m['created_at']))); ?> · <?php echo rpos_e((string) ($rpos_m['person'] ?? '')); ?></span>
                    <?php if ($rpos_void) : ?>
                        <span class="rpos-drawer-move-void"><?php echo rpos_t('rpos_cashups_drawer_voided'); ?>: <?php echo rpos_e((string) $rpos_m['void_reason']); ?></span>
                    <?php else : ?>
                        <details class="rpos-drawer-move-voiding"<?php echo isset($errors['void_' . $rpos_id]) ? ' open' : ''; ?>>
                            <summary><?php echo rpos_t('rpos_cashups_drawer_void'); ?></summary>
                            <form hx-post="<?php echo rpos_e(rpos_url('cashups/drawer_void/' . $rpos_id)); ?>" hx-target="#rpos_drawer_wrap" hx-swap="outerHTML" hx-sync="this:drop">
                                <?php echo rpos_csrf_field(); ?>
                                <label for="rpos_drawer_void_<?php echo $rpos_id; ?>" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_cashups_drawer_void_reason'); ?></label>
                                <input type="text" name="void_reason" id="rpos_drawer_void_<?php echo $rpos_id; ?>" class="tw-input" maxlength="255" autocomplete="off">
                                <?php echo $rpos_err('void_' . $rpos_id); ?>
                                <button type="submit" class="tw-btn tw-btn-sm tw-btn-danger"><?php echo rpos_t('rpos_cashups_drawer_void'); ?></button>
                            </form>
                        </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php endif; ?>
</div>
