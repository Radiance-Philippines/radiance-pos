<?php
/*
 * A wallet's fees alone (owner, 2026-11-09: "then mag add nalang ng input sa settings somewhere kung ilang percent yung
 * charge", and his dialog: "Owner may set it"), in the slide-over: Cash-in and Cash-out, each a percent of the amount
 * with its minimum, and whether a cashier may change a fee for one customer. The rest of the wallet stays Radiance
 * support's for whoever may not save the E-wallets tab (core/SettingsTabs, #320). POST config/save_wallet_fees/<id>.
 * @var array $wallet
 * @var array<string, string> $values Wallet_rules::values() / parse()
 * @var array<string, array{0: string, 1: list<string>}> $errors
 */
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? '<p class="rpos-cashup-field-error" role="alert">' . rpos_e(Office_rules::message($errors[$field])) . '</p>' : '';
$rpos_v = static fn (string $field): string => rpos_e($values[$field] ?? '');
$rpos_buttons = [['id' => 'submit', 'label' => \Radiance\Lang::line('rpos_ewallet_set_save'), 'icon' => 'save', 'css' => 'btn btn-primary']];
$rpos_action = rpos_url('config/save_wallet_fees/' . (int) $wallet['wallet_id']);
?>
<div id="rpos_wallet_fees_wrap" class="rpos-office-form rpos-ew-dialog rpos-ew-wallet-form" data-rpos-dialog-default="submit">
    <div hidden data-rpos-dialog-buttons="<?php echo rpos_e((string) json_encode($rpos_buttons)); ?>"></div>
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos_wallet_fees_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <p class="rpos-ew-fees-lead"><?php echo rpos_t('rpos_ewallet_fees_lead'); ?></p>
        <?php foreach (Wallet_store::SERVICES as $rpos_s) : ?>
            <?php if (($values[$rpos_s . '_on'] ?? '0') !== '1') {
                continue;
            } ?>
            <fieldset class="rpos-ew-service">
                <legend><?php echo rpos_icon($rpos_s === 'cash_in' ? 'arrow-down' : 'arrow-up'); ?><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_s); ?></legend>
                <?php if (($values[$rpos_s . '_mode'] ?? 'percent') === 'step') : ?>
                    <p class="rpos-ew-fees-note"><?php echo rpos_t('rpos_ewallet_fees_steps'); ?></p>
                <?php else : ?>
                    <span class="rpos-ew-fee-line"><span class="rpos-ew-fee-input"><input type="text" name="<?php echo $rpos_s; ?>_percent" value="<?php echo $rpos_v($rpos_s . '_percent'); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" aria-label="<?php echo rpos_t('rpos_ewallet_set_percent'); ?>"><span aria-hidden="true">%</span></span>
                        <span><?php echo rpos_t('rpos_ewallet_set_percent_of'); ?></span>
                        <span class="rpos-ew-fee-input"><span aria-hidden="true">₱</span><input type="text" name="<?php echo $rpos_s; ?>_minimum" value="<?php echo $rpos_v($rpos_s . '_minimum'); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" aria-label="<?php echo rpos_t('rpos_ewallet_set_minimum'); ?>"></span></span>
                    <small><?php echo rpos_t('rpos_ewallet_set_percent_help'); ?></small>
                    <?php echo $rpos_err($rpos_s . '_percent'); ?>
                    <?php echo $rpos_err($rpos_s . '_minimum'); ?>
                <?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        <label class="rpos-ew-check"><input type="hidden" name="fee_editable" value="0"><input type="checkbox" name="fee_editable" value="1"<?php echo ($values['fee_editable'] ?? '0') === '1' ? ' checked' : ''; ?>><span><b><?php echo rpos_t('rpos_ewallet_set_editable'); ?></b><small><?php echo rpos_t('rpos_ewallet_set_editable_help'); ?></small></span></label>
    </form>
</div>
