<?php
/*
 * What the drawer should hold against what was counted (#94; owner, 2026-10-25: "we need a way to reconcile"), line
 * by line with Cashup_store::reconcile (closing()'s own arithmetic, so it is the BIR readings' SHORT/OVER too):
 * Open Cash + cash sales - cash refunds + In/Out Cash - cash expenses = should be in the drawer; the cash counted;
 * SHORT / OVER in colour and in words; then the shift's other payments by type, as recorded (never in the drawer).
 * Drawn in the close form (views/reconcile.php) and again by cashups/ajax_cashup_total as the form is typed.
 * @var array|null $figures Cashup_store::reconcile(), null while the dates do not read
 * @var callable(int): string $money the amount with the shop's currency
 * @var callable(int): string $signed the same, with + or - before it
 * @var bool $gcash_asked GCash checked at the closing too (#166): what came in by GCash against the GCash app
 * A shift with e-wallet entries (#212) has the line "Cash-in and cash-out (net cash)" before the expected figure.
 */
?>
<div class="rpos-cashup-figures" id="rpos-cashup-figures" data-rpos-cashup-figures>
    <?php if ($figures === null) : ?>
        <p class="rpos-cashup-pending-note"><?php echo rpos_t('rpos_cashups_dates_first'); ?></p>
    <?php else : ?>
        <table class="rpos-cashup-sum">
            <tbody>
                <tr><th scope="row"><?php echo rpos_t('cashups_open_amount_cash'); ?></th><td><?php echo rpos_e($money($figures['opening'])); ?></td></tr>
                <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">+</span> <?php echo rpos_t('rpos_cashups_cash_sales'); ?></th><td><?php echo rpos_e($money($figures['cash_sales'])); ?></td></tr>
                <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&minus;</span> <?php echo rpos_t('rpos_cashups_cash_refunds'); ?></th><td><?php echo rpos_e($money($figures['cash_refunds'])); ?></td></tr>
<?php if ((int) $figures['transfer'] !== 0 || empty($figures['moves'])) : /* the typed In/Out Cash; a shift with moves from the register (#249) shows those instead */ ?>
                <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&plusmn;</span> <?php echo rpos_t('cashups_transfer_amount_cash'); ?></th><td><?php echo rpos_e($signed($figures['transfer'])); ?></td></tr>
<?php endif; ?>
                <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&minus;</span> <?php echo rpos_t('rpos_cashups_cash_expenses'); ?></th><td><?php echo rpos_e($money($figures['cash_expenses'])); ?></td></tr>
<?php if (!empty($figures['moves'])) : /* #249: the drawer's own cash in / out from the register, each move under its line */ ?>
                <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&plusmn;</span> <?php echo rpos_t('rpos_cashups_drawer_line'); ?></th><td><?php echo rpos_e($signed((int) $figures['cash_moves'])); ?></td></tr>
                <?php foreach ($figures['moves'] as $rpos_m) : ?>
                <tr class="rpos-cashup-move<?php echo $rpos_m['voided_at'] !== null ? ' is-voided' : ''; ?>"><th scope="row"><?php echo rpos_e(date('h:i A', strtotime((string) $rpos_m['created_at'])) . ' · ' . trim((string) ($rpos_m['person'] ?? '')) . ' · ' . \Radiance\Lang::line(Cash_moves::REASON_LINES[$rpos_m['reason']] ?? 'rpos_cashups_drawer_reason_other') . ((string) $rpos_m['note'] !== '' ? ' · ' . $rpos_m['note'] : '') . ($rpos_m['voided_at'] !== null ? ' · ' . \Radiance\Lang::line('rpos_cashups_drawer_voided') : '')); ?></th><td><?php echo rpos_e(($rpos_m['direction'] === 'in' ? '+' : '-') . $money((int) $rpos_m['amount'])); ?></td></tr>
                <?php endforeach; ?>
<?php endif; ?>
<?php if (!empty($figures['wallet_line'])) : /* #212: the shift's cash-in and cash-out money */ ?>
                <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&plusmn;</span> <?php echo rpos_t('rpos_ewallet_drawer_line'); ?></th><td><?php echo rpos_e($signed((int) $figures['wallet_cash'])); ?></td></tr>
<?php endif; ?>
                <tr class="rpos-cashup-expected"><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">=</span> <?php echo rpos_t('rpos_cashups_expected'); ?></th><td><?php echo rpos_e($money($figures['expected'])); ?></td></tr>
                <tr class="rpos-cashup-counted"><th scope="row"><?php echo rpos_t('rpos_cashups_counted'); ?></th><td><?php echo $figures['counted'] === null ? '&mdash;' : rpos_e($money($figures['counted'])); ?></td></tr>
            </tbody>
        </table>

        <?php
        $rpos_so = $figures['short_over'];
        $rpos_state = $rpos_so === null ? 'pending' : ($rpos_so < 0 ? 'short' : ($rpos_so > 0 ? 'over' : 'even'));
        ?>
        <div class="rpos-cashup-verdict rpos-cashup-<?php echo $rpos_state; ?>" role="status" data-rpos-cashup-state="<?php echo $rpos_state; ?>">
            <?php if ($rpos_state === 'pending') : ?>
                <span class="rpos-cashup-words"><?php echo rpos_t('rpos_cashups_not_counted'); ?></span>
            <?php else : ?>
                <span class="rpos-cashup-badge"><?php echo match ($rpos_state) {
                    'short' => rpos_t('rpos_cashups_badge_short'),
                    'over' => rpos_t('rpos_cashups_badge_over'),
                    default => rpos_t('rpos_cashups_badge_even'),
                }; ?></span>
                <span class="rpos-cashup-words"><?php echo match ($rpos_state) {
                    'short' => rpos_t('rpos_cashups_words_short', $money(abs($rpos_so))),
                    'over' => rpos_t('rpos_cashups_words_over', $money(abs($rpos_so))),
                    default => rpos_t('rpos_cashups_words_even'),
                }; ?></span>
            <?php endif; ?>
        </div>

        <?php if (!empty($gcash_asked)) : ?>
            <?php $rpos_gso = $figures['gcash_short_over']; ?>
            <div class="rpos-cashup-gcash">
                <h5 class="rpos-cashup-other-title"><?php echo rpos_t('rpos_cashups_gcash'); ?></h5>
                <table class="rpos-cashup-sum">
                    <tbody>
                        <tr><th scope="row"><?php echo rpos_t('rpos_cashups_gcash_expected'); ?></th><td><?php echo rpos_e($money($figures['gcash_expected'])); ?></td></tr>
                        <tr class="rpos-cashup-counted"><th scope="row"><?php echo rpos_t('rpos_cashups_gcash_counted'); ?></th><td><?php echo $figures['gcash_counted'] === null ? '&mdash;' : rpos_e($money($figures['gcash_counted'])); ?></td></tr>
                    </tbody>
                </table>
                <?php if ($rpos_gso !== null) : ?>
                    <div class="rpos-cashup-verdict rpos-cashup-<?php echo $rpos_gso < 0 ? 'short' : ($rpos_gso > 0 ? 'over' : 'even'); ?>" role="status">
                        <span class="rpos-cashup-badge"><?php echo $rpos_gso < 0 ? rpos_t('rpos_cashups_badge_short') : ($rpos_gso > 0 ? rpos_t('rpos_cashups_badge_over') : rpos_t('rpos_cashups_badge_even')); ?></span>
                        <span class="rpos-cashup-words"><?php echo $rpos_gso < 0 ? rpos_t('rpos_cashups_gcash_words_short', $money(abs($rpos_gso))) : ($rpos_gso > 0 ? rpos_t('rpos_cashups_gcash_words_over', $money($rpos_gso)) : rpos_t('rpos_cashups_gcash_words_even')); ?></span>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="rpos-cashup-other">
            <h5 class="rpos-cashup-other-title"><?php echo rpos_t('rpos_cashups_other_payments'); ?></h5>
            <?php if ($figures['other'] === []) : ?>
                <p class="rpos-cashup-other-none"><?php echo rpos_t('rpos_cashups_other_none'); ?></p>
            <?php else : ?>
                <ul class="rpos-cashup-other-list">
                    <?php foreach ($figures['other'] as $rpos_type => $rpos_amount) : ?>
                        <li><span><?php echo rpos_e((string) $rpos_type); ?></span><span><?php echo rpos_e($money($rpos_amount)); ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
