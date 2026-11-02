<?php
/*
 * "I-verify ang opening cash - Shift n" (#94, #110; owner, 2026-10-25: "we should make the opening cash before
 * operating."): drawn in #rpos-register in place of the sale while Cashup_gate blocks (Settings > General > Cash
 * count on, the shop has no shift open, the sale is empty, not Return mode, not "super"); Shift n is the day's next
 * by order, the Cash count page's own wording. The opening cash (Panimulang cash) is
 * prefilled with the shop's default; Open posts it (sales/open_cash, the CSRF token in the form and in <body
 * hx-headers>) and the register comes back ready to sell. The ways out stay on the card: Return mode, the last
 * receipt again, Daily Sales. A scan refused meanwhile rides along (item) and is added once the count is open.
 * Phones and touch screens: 44 px targets and a 16 px field (public/css/rpos-sales.css .rpos-cash-open).
 * @var int $shift the shift this opens (the day's next)
 * @var string $amount_text the amount in the field (the default, or what was typed)
 * @var string $default_text the shop's default with its currency, '' none
 * @var string $error what to fix, '' nothing
 * @var string $item the scan to add after opening, '' none
 * @var string $cashier
 * @var string $currency_symbol
 * @var bool $currency_after
 * @var int|null $last_receipt the sale just completed in this session
 * @var bool $can_takings
 * @var array $wallets with e-wallets on (#212): each wallet's balance as typed (Wallet_store::typed_counts); absent off
 */
$rpos_addon = '<span class="rpos-cash-open-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>';
$rpos_described = 'rpos-cash-open-note' . ($error !== '' ? ' rpos-cash-open-error' : '');
?>
<div id="rpos-register-messages"></div>

<section class="rpos-cash-open" aria-labelledby="rpos-cash-open-title" data-rpos-cash-open>
    <div class="rpos-cash-open-card">
        <div class="rpos-cash-open-icon" aria-hidden="true"><span class="glyphicon glyphicon-piggy-bank"></span></div>
        <h2 class="rpos-cash-open-title" id="rpos-cash-open-title"><?php echo rpos_t('rpos_cashups_verify_opening', (string) $shift); ?></h2>
        <p class="rpos-cash-open-lead"><?php echo rpos_t('rpos_cashups_open_lead'); ?></p>
        <?php if ($cashier !== '') : ?>
            <p class="rpos-cash-open-who"><?php echo rpos_t('rpos_cashups_open_cashier', $cashier); ?></p>
        <?php endif; ?>

        <form class="rpos-cash-open-form" id="rpos-cash-open-form" method="post" action="<?php echo rpos_e(rpos_url('sales/open_cash')); ?>"
              hx-post="<?php echo rpos_e(rpos_url('sales/open_cash')); ?>" hx-disabled-elt="find button[type=submit]" novalidate autocomplete="off">
            <?php echo rpos_csrf_field(); ?>
            <?php if ($item !== '') : ?>
                <input type="hidden" name="item" value="<?php echo rpos_e($item); ?>">
            <?php endif; ?>
            <label for="rpos-cash-open-amount" class="rpos-cash-open-label"><?php echo rpos_t('cashups_open_amount_cash'); ?></label>
            <div class="rpos-cash-open-field<?php echo $error !== '' ? ' has-error' : ''; ?>">
                <?php echo $currency_after ? '' : $rpos_addon; ?>
                <input type="text" name="open_amount_cash" id="rpos-cash-open-amount" class="tw-input rpos-cash-open-input" value="<?php echo rpos_e($amount_text); ?>"
                       inputmode="decimal" enterkeyhint="go" autocomplete="off" placeholder="0.00" required aria-required="true"
                       aria-describedby="<?php echo $rpos_described; ?>"<?php echo $error !== '' ? ' aria-invalid="true"' : ''; ?>>
                <?php echo $currency_after ? $rpos_addon : ''; ?>
            </div>
            <p class="rpos-cash-open-note" id="rpos-cash-open-note">
                <?php echo $default_text !== '' ? rpos_t('rpos_cashups_open_default_note', $default_text) : rpos_t('rpos_cashups_open_no_default'); ?>
            </p>
            <?php if ($error !== '') : ?>
                <p class="rpos-cash-open-error" id="rpos-cash-open-error" role="alert"><?php echo rpos_e($error); ?></p>
            <?php endif; ?>
            <?php if ($item !== '') : ?>
                <p class="rpos-cash-open-kept" role="status"><?php echo rpos_t('rpos_cashups_open_item_kept', $item); ?></p>
            <?php endif; ?>
<?php if (!empty($wallets)) : /* #212: each wallet's balance from its app, at every opening */ ?>
<?php $errors = $wallet_errors; $rpos_addon = '<span class="rpos-cashup-amount-symbol" aria-hidden="true">' . rpos_e($currency_symbol) . '</span>'; ?>
<?php require dirname(__DIR__, 2) . '/cashups/views/opening_wallets.php'; ?>
<?php endif; ?>
            <button type="submit" class="tw-btn tw-btn-success rpos-cash-open-submit" id="rpos-cash-open-submit">
                <span class="glyphicon glyphicon-ok" aria-hidden="true"></span> <?php echo rpos_t('rpos_cashups_open_button'); ?>
            </button>
        </form>

        <div class="rpos-cash-open-more">
            <p class="rpos-cash-open-more-title"><?php echo rpos_t('rpos_cashups_open_ways_out'); ?></p>
            <div class="rpos-cash-open-links">
                <button type="button" class="tw-btn tw-btn-sm rpos-cash-open-link" id="rpos-cash-open-return"
                        hx-post="<?php echo rpos_e(rpos_url('sales/change_mode')); ?>" hx-vals='{"mode":"return"}'>
                    <span class="glyphicon glyphicon-share-alt" aria-hidden="true"></span> <?php echo rpos_t('sales_return'); ?>
                </button>
                <?php if ($last_receipt !== null) : ?>
                    <a class="tw-btn tw-btn-sm rpos-cash-open-link" id="rpos-cash-open-receipt" href="<?php echo rpos_e(rpos_url('sales/receipt/' . $last_receipt)); ?>">
                        <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_cashups_open_reprint'); ?>
                    </a>
                <?php endif; ?>
                <?php if ($can_takings) : ?>
                    <a class="tw-btn tw-btn-sm rpos-cash-open-link" id="rpos-cash-open-takings" href="<?php echo rpos_e(rpos_url('sales/manage')); ?>">
                        <span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span> <?php echo rpos_t('sales_takings'); ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
