<?php
/*
 * A wallet in three steps (#212; docs/study-212 screen 5; the owner's rule: long flows step by step, Back / Next and a
 * rail of the steps): 1 the wallet (GCash, Maya or another e-wallet; its branch or the whole shop; its name; the
 * number's last 4 digits; whether it takes this branch's sales paid with its payment type; whether it is a partner-
 * outlet wallet), 2 its services and fees (Cash-in and Cash-out: on or off, a percent with a minimum or a fee for each
 * step of the amount or part of it, how a cash-out's fee is usually paid; bills payment later; whether a cashier may
 * change a fee; the customer's slip), 3 the balance it starts with (a new wallet only: its first count). Every step's
 * fields are in the form, the others hidden, so Back keeps what was typed. The footer's buttons are the step's
 * (data-rpos-dialog-buttons): Next; Back and Next; Back and Save. POST config/save_wallet/<id>.
 * @var array|null $wallet the wallet being changed, null for a new one
 * @var string $step wallet | services | start
 * @var array<string, string> $values Wallet_rules::values() / parse()
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var array<int, string> $locations
 */
$rpos_steps = $wallet === null ? Wallet_rules::STEPS : ['wallet', 'services'];
$rpos_at = (int) array_search($step, $rpos_steps, true);
$rpos_last = $rpos_at === count($rpos_steps) - 1;
$rpos_buttons = array_values(array_filter([
    $rpos_at > 0 ? ['id' => 'back', 'label' => \Radiance\Lang::line('rpos_ewallet_back'), 'icon' => 'chevron-left', 'css' => 'btn btn-default'] : null,
    $rpos_last ? ['id' => 'submit', 'label' => \Radiance\Lang::line('rpos_ewallet_set_save'), 'icon' => 'save', 'css' => 'btn btn-primary']
        : ['id' => 'next', 'label' => \Radiance\Lang::line('rpos_ewallet_next'), 'icon' => 'chevron-right', 'css' => 'btn btn-primary'],
]));
$rpos_action = rpos_url('config/save_wallet/' . (int) ($wallet['wallet_id'] ?? 0));
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? '<p class="rpos-cashup-field-error" role="alert">' . rpos_e(Office_rules::message($errors[$field])) . '</p>' : '';
$rpos_v = static fn (string $field): string => rpos_e($values[$field] ?? '');
$rpos_tick = static fn (string $field, string $label_key, array $args = [], string $help = ''): string => '<label class="rpos-ew-check"><input type="hidden" name="' . $field . '" value="0"><input type="checkbox" name="' . $field . '" value="1"'
    . (($values[$field] ?? '0') === '1' ? ' checked' : '') . '><span><b>' . rpos_t($label_key, ...$args) . '</b>' . ($help !== '' ? '<small>' . rpos_t($help, ...$args) . '</small>' : '') . '</span></label>';
$rpos_type = $values['provider'] === 'other' ? ($values['payment_type'] !== '' ? $values['payment_type'] : 'E-wallet') : Wallet_store::PAYMENT_TYPES[$values['provider']] ?? 'GCash';
?>
<div id="rpos_wallet_wrap" class="rpos-office-form rpos-ew-dialog rpos-ew-wallet-form" data-rpos-dialog-default="<?php echo $rpos_last ? 'submit' : 'next'; ?>">
    <div hidden data-rpos-dialog-buttons="<?php echo rpos_e((string) json_encode($rpos_buttons)); ?>"></div>
    <ol class="rpos-ew-steps" aria-label="<?php echo rpos_t('rpos_ewallet_steps'); ?>">
        <?php foreach ($rpos_steps as $rpos_i => $rpos_s) : ?>
            <li class="<?php echo $rpos_i === $rpos_at ? 'is-on' : ($rpos_i < $rpos_at ? 'is-done' : ''); ?>"<?php echo $rpos_i === $rpos_at ? ' aria-current="step"' : ''; ?>><span class="rpos-ew-step-n" aria-hidden="true"><?php echo $rpos_i < $rpos_at ? rpos_icon('check') : (string) ($rpos_i + 1); ?></span><?php echo rpos_t('rpos_ewallet_set_step_' . $rpos_s); ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-cashup-shift-form-alert" role="alert"><?php echo rpos_e(Office_rules::message($errors['_'])); ?></p>
    <?php endif; ?>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos_wallet_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos_wallet_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
        <input type="hidden" name="step" value="<?php echo rpos_e($step); ?>">

        <section data-rpos-ew-step="wallet"<?php echo $step === 'wallet' ? '' : ' hidden'; ?>>
            <p class="rpos-cashup-amount-label" id="rpos_ew_provider_label"><?php echo rpos_t('rpos_ewallet_set_provider'); ?></p>
            <div class="rpos-seg" role="radiogroup" aria-labelledby="rpos_ew_provider_label">
                <?php foreach (['gcash' => 'smartphone', 'maya' => 'smartphone', 'other' => 'wallet'] as $rpos_p => $rpos_icon_name) : ?>
                    <label class="rpos-seg-option"><input type="radio" name="provider" value="<?php echo $rpos_p; ?>"<?php echo $values['provider'] === $rpos_p ? ' checked' : ''; ?>
                        hx-post="<?php echo rpos_e($rpos_action); ?>" hx-trigger="change" hx-target="#rpos_wallet_wrap" hx-swap="outerHTML" hx-vals='{"rpos_action": "change"}'>
                        <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t('rpos_ewallet_set_provider_' . $rpos_p); ?></span></label>
                <?php endforeach; ?>
            </div>
            <?php if ($values['provider'] === 'other') : ?>
                <label for="rpos_ew_type" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_set_type'); ?></label>
                <input type="text" name="payment_type" id="rpos_ew_type" value="<?php echo $rpos_v('payment_type'); ?>" class="tw-input" maxlength="30" autocomplete="off" aria-describedby="rpos_ew_type_help">
                <p class="rpos-cashup-amount-note" id="rpos_ew_type_help"><?php echo rpos_t('rpos_ewallet_set_type_help'); ?></p>
                <?php echo $rpos_err('payment_type'); ?>
            <?php else : ?>
                <input type="hidden" name="payment_type" value="<?php echo rpos_e($rpos_type); ?>">
            <?php endif; ?>
            <label for="rpos_ew_branch" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_set_branch'); ?></label>
            <select name="location_id" id="rpos_ew_branch" class="tw-input">
                <option value="0"<?php echo $values['location_id'] === '0' ? ' selected' : ''; ?>><?php echo rpos_t('rpos_ewallet_set_shop_wide'); ?></option>
                <?php foreach ($locations as $rpos_id => $rpos_name) : ?>
                    <option value="<?php echo (int) $rpos_id; ?>"<?php echo $values['location_id'] === (string) $rpos_id ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name); ?></option>
                <?php endforeach; ?>
            </select>
            <?php echo $rpos_err('location_id'); ?>
            <label for="rpos_ew_name" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_set_name'); ?></label>
            <input type="text" name="name" id="rpos_ew_name" value="<?php echo $rpos_v('name'); ?>" class="tw-input" maxlength="<?php echo Wallet_rules::NAME_MAX; ?>" autocomplete="off" placeholder="<?php echo rpos_e(trim(($locations[(int) $values['location_id']] ?? '') . ' ' . $rpos_type)); ?>">
            <?php echo $rpos_err('name'); ?>
            <label for="rpos_ew_last4" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_set_last4'); ?></label>
            <input type="text" name="number_last4" id="rpos_ew_last4" value="<?php echo $rpos_v('number_last4'); ?>" class="tw-input rpos-ew-last4-input" inputmode="numeric" maxlength="4" autocomplete="off" placeholder="0000">
            <?php echo $rpos_err('number_last4'); ?>
            <?php echo $rpos_tick('takes_sales', 'rpos_ewallet_set_takes', [$rpos_type], 'rpos_ewallet_set_takes_help'); ?>
            <?php echo $rpos_err('takes_sales'); ?>
            <?php echo $rpos_tick('partner_outlet', 'rpos_ewallet_set_partner', [], 'rpos_ewallet_set_partner_help'); ?>
        </section>

        <section data-rpos-ew-step="services"<?php echo $step === 'services' ? '' : ' hidden'; ?>>
            <?php foreach (Wallet_store::SERVICES as $rpos_s) : ?>
                <fieldset class="rpos-ew-service">
                    <legend><?php echo rpos_icon($rpos_s === 'cash_in' ? 'arrow-down' : 'arrow-up'); ?><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_s); ?></legend>
                    <?php echo $rpos_tick($rpos_s . '_on', 'rpos_ewallet_set_service_on', [], ''); ?>
                    <div class="rpos-ew-fee-modes" role="radiogroup" aria-label="<?php echo rpos_t('rpos_ewallet_fee'); ?>">
                        <label class="rpos-ew-fee-mode"><input type="radio" name="<?php echo $rpos_s; ?>_mode" value="percent"<?php echo $values[$rpos_s . '_mode'] === 'percent' ? ' checked' : ''; ?>>
                            <span class="rpos-ew-fee-line"><span class="rpos-ew-fee-input"><input type="text" name="<?php echo $rpos_s; ?>_percent" value="<?php echo $rpos_v($rpos_s . '_percent'); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" aria-label="<?php echo rpos_t('rpos_ewallet_set_percent'); ?>"><span aria-hidden="true">%</span></span>
                                <span><?php echo rpos_t('rpos_ewallet_set_percent_of'); ?></span>
                                <span class="rpos-ew-fee-input"><span aria-hidden="true">₱</span><input type="text" name="<?php echo $rpos_s; ?>_minimum" value="<?php echo $rpos_v($rpos_s . '_minimum'); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" aria-label="<?php echo rpos_t('rpos_ewallet_set_minimum'); ?>"></span>
                                <small><?php echo rpos_t('rpos_ewallet_set_percent_help'); ?></small></span></label>
                        <label class="rpos-ew-fee-mode"><input type="radio" name="<?php echo $rpos_s; ?>_mode" value="step"<?php echo $values[$rpos_s . '_mode'] === 'step' ? ' checked' : ''; ?>>
                            <span class="rpos-ew-fee-line"><span class="rpos-ew-fee-input"><span aria-hidden="true">₱</span><input type="text" name="<?php echo $rpos_s; ?>_step_fee" value="<?php echo $rpos_v($rpos_s . '_step_fee'); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" aria-label="<?php echo rpos_t('rpos_ewallet_set_step_fee'); ?>"></span>
                                <span><?php echo rpos_t('rpos_ewallet_set_per'); ?></span>
                                <span class="rpos-ew-fee-input"><span aria-hidden="true">₱</span><input type="text" name="<?php echo $rpos_s; ?>_step_per" value="<?php echo $rpos_v($rpos_s . '_step_per'); ?>" class="tw-input tw-input-sm" inputmode="decimal" autocomplete="off" aria-label="<?php echo rpos_t('rpos_ewallet_set_step_per'); ?>"></span>
                                <span><?php echo rpos_t('rpos_ewallet_set_or_part'); ?></span>
                                <small><?php echo rpos_t('rpos_ewallet_set_step_help'); ?></small></span></label>
                    </div>
                    <?php foreach (['percent', 'minimum', 'step_fee', 'step_per'] as $rpos_part) : ?>
                        <?php echo $rpos_err($rpos_s . '_' . $rpos_part); ?>
                    <?php endforeach; ?>
                    <?php if ($rpos_s === 'cash_out') : ?>
                        <p class="rpos-cashup-amount-label" id="rpos_ew_paid_label"><?php echo rpos_t('rpos_ewallet_set_fee_paid'); ?></p>
                        <div class="rpos-seg" role="radiogroup" aria-labelledby="rpos_ew_paid_label">
                            <?php foreach ([Wallet_store::FEE_WALLET => ['smartphone', 'rpos_ewallet_fee_paid_wallet'], Wallet_store::FEE_CASH => ['banknote', 'rpos_ewallet_fee_paid_cash']] as $rpos_p => [$rpos_icon_name, $rpos_label]) : ?>
                                <label class="rpos-seg-option"><input type="radio" name="cash_out_fee_paid" value="<?php echo $rpos_p; ?>"<?php echo $values['cash_out_fee_paid'] === $rpos_p ? ' checked' : ''; ?>>
                                    <span class="rpos-seg-face"><?php echo rpos_icon($rpos_icon_name); ?><?php echo rpos_t($rpos_label, $rpos_type); ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <p class="rpos-cashup-amount-note"><?php echo rpos_t('rpos_ewallet_set_fee_paid_help'); ?></p>
                    <?php else : ?>
                        <input type="hidden" name="cash_in_fee_paid" value="<?php echo Wallet_store::FEE_CASH; ?>">
                    <?php endif; ?>
                </fieldset>
            <?php endforeach; ?>
            <fieldset class="rpos-ew-service is-later">
                <legend><?php echo rpos_icon('receipt-text'); ?><?php echo rpos_t('rpos_ewallet_set_bills'); ?></legend>
                <p><?php echo rpos_t('rpos_ewallet_set_bills_later'); ?></p>
            </fieldset>
            <?php echo $rpos_tick('fee_editable', 'rpos_ewallet_set_editable', [], 'rpos_ewallet_set_editable_help'); ?>
            <?php echo $rpos_tick('service_slip', 'rpos_ewallet_set_slip', [], 'rpos_ewallet_set_slip_help'); ?>
        </section>

        <?php if ($wallet === null) : ?>
        <section data-rpos-ew-step="start"<?php echo $step === 'start' ? '' : ' hidden'; ?>>
            <label for="rpos_ew_start" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_set_start'); ?></label>
            <div class="rpos-cashup-amount-field<?php echo isset($errors['start']) ? ' has-error' : ''; ?>">
                <span class="rpos-cashup-amount-symbol" aria-hidden="true">₱</span>
                <input type="text" name="start" id="rpos_ew_start" value="<?php echo $rpos_v('start'); ?>" class="tw-input rpos-cashup-amount-input" inputmode="decimal" autocomplete="off" placeholder="0.00" aria-describedby="rpos_ew_start_help">
            </div>
            <p class="rpos-cashup-amount-note" id="rpos_ew_start_help"><?php echo rpos_t('rpos_ewallet_set_start_help', $rpos_type); ?></p>
            <?php echo $rpos_err('start'); ?>
        </section>
        <?php endif; ?>
    </form>
</div>
