<?php
/*
 * New customer from the register (RadOSPOS opens customers/view in a dialog): the fields a cashier fills at the
 * counter. SC / PWD gives the 20% percent discount (RadOSPOS customer form; DECISIONS Q10). Saved, the customer
 * is chosen for the sale.
 */
$v = static fn (string $key): string => rpos_e($values[$key] ?? '');
$field = 'tw-input tw-input-sm touch:tw-h-[44px] touch:tw-text-base';
?>
<form id="rpos-customer-form" class="rpos-form" hx-post="<?php echo rpos_url('sales/save_customer'); ?>" hx-target="#rpos-sales-dialog-body" hx-swap="innerHTML" autocomplete="off">
    <?php if ($errors !== []) : ?>
        <div class="tw-alert tw-alert-danger tw-pr-[35px]" role="alert">
            <?php foreach ($errors as $error) : ?>
                <div><?php echo rpos_e($error); ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="rpos-form-row">
        <label for="rpos-first-name" class="rpos-form-label rpos-required"><?php echo rpos_t('common_first_name'); ?></label>
        <input type="text" name="first_name" id="rpos-first-name" class="<?php echo $field; ?>" value="<?php echo $v('first_name'); ?>" maxlength="255" required autocapitalize="words">
    </div>
    <div class="rpos-form-row">
        <label for="rpos-last-name" class="rpos-form-label rpos-required"><?php echo rpos_t('common_last_name'); ?></label>
        <input type="text" name="last_name" id="rpos-last-name" class="<?php echo $field; ?>" value="<?php echo $v('last_name'); ?>" maxlength="255" required autocapitalize="words">
    </div>
    <div class="rpos-form-row">
        <label for="rpos-phone" class="rpos-form-label"><?php echo rpos_t('common_phone_number'); ?></label>
        <input type="tel" name="phone_number" id="rpos-phone" class="<?php echo $field; ?>" value="<?php echo $v('phone_number'); ?>" maxlength="255" inputmode="tel">
    </div>
    <div class="rpos-form-row">
        <label for="rpos-email" class="rpos-form-label"><?php echo rpos_t('common_email'); ?></label>
        <input type="email" name="email" id="rpos-email" class="<?php echo $field; ?>" value="<?php echo $v('email'); ?>" maxlength="255" inputmode="email" autocapitalize="off">
    </div>
    <div class="rpos-form-row">
        <label for="rpos-discount-code" class="rpos-form-label"><?php echo rpos_t('customers_discount_code'); ?></label>
        <div>
            <select name="discount_code" id="rpos-discount-code" class="rpos-picker rpos-picker-full">
                <?php foreach (['' => 'rpos_sales_discount_code_none', 'SC' => 'rpos_sales_discount_code_sc', 'PWD' => 'rpos_sales_discount_code_pwd'] as $code => $line) : ?>
                    <option value="<?php echo $code; ?>"<?php echo ($values['discount_code'] ?? '') === $code ? ' selected' : ''; ?>><?php echo rpos_t($line); ?></option>
                <?php endforeach; ?>
            </select>
            <p class="rpos-form-help"><?php echo rpos_t('rpos_sales_discount_code_hint'); ?></p>
        </div>
    </div>
    <div class="rpos-form-row">
        <span class="rpos-form-label"></span>
        <label class="rpos-check">
            <input type="checkbox" name="consent" value="1"<?php echo ($values['consent'] ?? '') !== '' ? ' checked' : ''; ?>>
            <span class="rpos-required"><?php echo rpos_t('customers_consent'); ?></span>
        </label>
    </div>
    <div class="rpos-form-actions">
        <button type="button" class="tw-btn tw-btn-sm" data-dialog-close><?php echo rpos_t('common_close'); ?></button>
        <button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_t('common_submit'); ?></button>
    </div>
</form>
