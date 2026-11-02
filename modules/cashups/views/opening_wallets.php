<?php
/*
 * A shift's opening with e-wallets on (#212; the owner's dialog: the wallet's balance asked at every opening): each
 * wallet's balance from its app beside the opening cash, against its last count and the moves recorded since; when it
 * differs (money moved between shifts and not recorded) the difference is said and a remark asked, like a drawer that
 * is off. Kept with the shift (rpos_wallet_counts, "opening").
 * @var array<int, array> $wallets Cashups_wallets::wallet_counts()
 * @var string $wallet_remark
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var callable(int): string $money_text
 * @var callable(string): string $time_text
 */
$rpos_any_off = false;
?>
<div class="rpos-ew-opening">
    <?php foreach ($wallets as $rpos_wid => $rpos_c) : ?>
        <?php
        $rpos_ww = $rpos_c['wallet'];
        $rpos_last = $rpos_c['lines']['count'];
        $rpos_any_off = $rpos_any_off || ($rpos_c['off'] !== null && $rpos_c['off'] !== 0);
        ?>
        <label for="wallet_counted_<?php echo (int) $rpos_wid; ?>" class="rpos-cashup-amount-label"><?php echo rpos_icon('smartphone'); ?><?php echo rpos_t('rpos_ewallet_balance_now', (string) $rpos_ww['payment_type']); ?> · <?php echo rpos_e((string) $rpos_ww['name']); ?></label>
        <div class="rpos-cashup-amount-field<?php echo isset($errors['wallet_' . $rpos_wid]) ? ' has-error' : ''; ?>">
            <?php echo $currency_after ? '' : $rpos_addon; ?>
            <input type="text" name="wallet_counted[<?php echo (int) $rpos_wid; ?>]" id="wallet_counted_<?php echo (int) $rpos_wid; ?>" value="<?php echo rpos_e($rpos_c['text']); ?>" class="tw-input rpos-cashup-amount-input"
                   inputmode="decimal" autocomplete="off" placeholder="0.00" aria-describedby="wallet_counted_note_<?php echo (int) $rpos_wid; ?>">
            <?php echo $currency_after ? $rpos_addon : ''; ?>
        </div>
        <p class="rpos-cashup-amount-note" id="wallet_counted_note_<?php echo (int) $rpos_wid; ?>"><?php echo $rpos_last === null ? rpos_t('rpos_ewallet_opening_none')
            : rpos_t('rpos_ewallet_opening_note', $money_text((int) $rpos_last['counted']), $time_text((string) $rpos_last['counted_at']), $money_text((int) $rpos_c['expected'])); ?></p>
        <?php if ($rpos_c['off'] !== null && $rpos_c['off'] !== 0) : ?>
            <p class="rpos-ew-enough is-low" role="status"><?php echo rpos_icon('circle-alert'); ?><span><?php echo rpos_t($rpos_c['off'] < 0 ? 'rpos_ewallet_opening_less' : 'rpos_ewallet_opening_more', $money_text(abs((int) $rpos_c['off']))); ?></span></p>
        <?php endif; ?>
        <?php if (isset($errors['wallet_' . $rpos_wid])) : ?>
            <p class="rpos-cashup-field-error" role="alert"><?php echo rpos_e(Office_rules::message($errors['wallet_' . $rpos_wid])); ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($rpos_any_off || isset($errors['wallet_remark'])) : ?>
        <label for="wallet_remark" class="rpos-cashup-amount-label"><?php echo rpos_t('rpos_ewallet_remark_label'); ?></label>
        <textarea name="wallet_remark" id="wallet_remark" rows="2" maxlength="255" class="tw-input tw-input-sm<?php echo isset($errors['wallet_remark']) ? ' has-error' : ''; ?>"><?php echo "\n" . rpos_e($wallet_remark); ?></textarea>
        <?php if (isset($errors['wallet_remark'])) : ?>
            <p class="rpos-cashup-field-error" role="alert"><?php echo rpos_e(Office_rules::message($errors['wallet_remark'])); ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>
