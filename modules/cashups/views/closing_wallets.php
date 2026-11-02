<?php
/*
 * A closing's second step (#212, views/closing_steps.php): each wallet's lines (views/wallet_lines.php) and, once its
 * balance is typed, SHORT / OVER against what it should hold; drawn again as it is typed (cashups/closing_figures,
 * "wallets").
 * @var array $parts Cashups::closing_parts() (wallets: Cashups::wallet_counts())
 * @var callable(int): string $money_text
 * @var callable(string): string $time_text
 */
?>
<div class="rpos-ew-closing-wallets" data-rpos-ew-verdicts>
    <?php foreach ($parts['wallets'] as $rpos_c) : ?>
        <?php
        $rpos_ww = $rpos_c['wallet'];
        $rpos_wl = $rpos_c['lines'];
        $money = $money_text;
        $time = $time_text;
        $rpos_off = $rpos_c['off'];
        ?>
        <div class="rpos-ew-closing-wallet">
            <h5 class="rpos-cashup-other-title"><?php echo rpos_e((string) $rpos_ww['name']); ?></h5>
            <?php require __DIR__ . '/wallet_lines.php'; ?>
            <table class="rpos-cashup-sum"><tbody><tr class="rpos-cashup-counted"><th scope="row"><?php echo rpos_t('rpos_ewallet_balance_app'); ?></th><td><?php echo $rpos_c['counted'] === null ? '&mdash;' : rpos_e($money($rpos_c['counted'])); ?></td></tr></tbody></table>
            <?php if ($rpos_off !== null) : ?>
                <div class="rpos-cashup-verdict rpos-cashup-<?php echo $rpos_off < 0 ? 'short' : ($rpos_off > 0 ? 'over' : 'even'); ?>" role="status">
                    <span class="rpos-cashup-badge"><?php echo $rpos_off < 0 ? rpos_t('rpos_cashups_badge_short') : ($rpos_off > 0 ? rpos_t('rpos_cashups_badge_over') : rpos_t('rpos_cashups_badge_even')); ?></span>
                    <span class="rpos-cashup-words"><?php echo $rpos_off < 0 ? rpos_t('rpos_ewallet_words_short', (string) $rpos_ww['payment_type'], $money(abs($rpos_off))) : ($rpos_off > 0 ? rpos_t('rpos_ewallet_words_over', (string) $rpos_ww['payment_type'], $money($rpos_off)) : rpos_t('rpos_ewallet_words_even', (string) $rpos_ww['payment_type'])); ?></span>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
