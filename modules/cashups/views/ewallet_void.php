<?php
/*
 * Void a cash-in or cash-out (#212): with a reason (the Void permission, sales_delete), only while its shift is open; the
 * fee's invoice is voided the same way a sale is (#97). After the shift closes nothing changes: the owner or an admin
 * records an adjustment in the open shift (Move money), with its reason.
 * @var array|null $entry
 * @var string|null $problem why it can't be voided now (a language key)
 * @var string $reason
 * @var array<string, array{0: string, 1: list<string>}> $errors
 */
$rpos_action = $entry !== null ? rpos_url('cashups/ewallet_void/' . (int) $entry['entry_id']) : '';
?>
<div id="rpos_ewallet_void_wrap" class="rpos-office-form rpos-ew-dialog" data-rpos-dialog-default="submit">
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <?php if ($problem !== null) : ?>
        <div hidden data-rpos-dialog-buttons="<?php echo rpos_e((string) json_encode([['id' => 'close', 'label' => \Radiance\Lang::line('rpos_ewallet_close'), 'icon' => 'remove', 'css' => 'btn btn-default']])); ?>"></div>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_t($problem); ?></p>
    <?php else : ?>
        <p class="rpos-ew-recap"><?php echo rpos_icon('ban'); ?><b><?php echo rpos_e($kind_label((string) $entry['kind']) . ' · ' . $money((int) $entry['amount'])); ?></b>
            <span><?php echo rpos_t('rpos_ewallet_void_what', (string) $entry['wallet_name'], (string) $entry['reference'], $money((int) $entry['fee'])); ?></span></p>
        <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos_ewallet_void_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
              hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos_ewallet_void_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
            <?php echo rpos_csrf_field(); ?>
            <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
            <p class="rpos-cashup-shift-form-lead"><?php echo rpos_t($entry['sale_id'] !== null ? 'rpos_ewallet_void_lead_invoice' : 'rpos_ewallet_void_lead'); ?></p>
            <label for="rpos_ew_void_reason" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_void_reason'); ?></label>
            <textarea name="reason" id="rpos_ew_void_reason" rows="3" maxlength="255" class="tw-input tw-input-sm<?php echo isset($errors['reason']) ? ' has-error' : ''; ?>"><?php echo "\n" . rpos_e($reason); ?></textarea>
            <?php if (isset($errors['reason'])) : ?>
                <p class="rpos-cashup-field-error" role="alert"><?php echo rpos_e(Office_rules::message($errors['reason'])); ?></p>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>
