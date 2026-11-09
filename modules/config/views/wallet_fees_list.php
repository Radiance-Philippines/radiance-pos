<?php
/*
 * Settings > E-wallets' fees for the shop's owner or admin (owner, 2026-11-09: "Owner may set it"): drawn after the tab
 * the rest of the shop sees read-only (views/page.php; Settings are the system user's, core/Support::SYSTEM_ONLY), one
 * line a wallet with its Cash-in and Cash-out fee and "Set fees" (views/wallet_fees.php). Redrawn out of band after a
 * save ($oob).
 * @var bool $ewallets_on
 * @var bool $can_ewallets
 * @var list<array<string, mixed>> $wallets
 */
$rpos_active = array_values(array_filter($wallets ?? [], static fn (array $w): bool => (int) ($w['archived'] ?? 0) === 0));
?>
<section id="rpos-ew-fees" class="rpos-ew-fees" aria-labelledby="rpos-ew-fees-title"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php if (!empty($ewallets_on) && $rpos_active !== []) : ?>
    <h4 id="rpos-ew-fees-title" class="rpos-ew-wallets-title"><?php echo rpos_icon('percent'); ?><?php echo rpos_t('rpos_ewallet_fees_title'); ?></h4>
    <p class="rpos-ew-fees-lead"><?php echo rpos_t('rpos_ewallet_fees_lead'); ?></p>
    <ul class="rpos-ew-fees-list" role="list">
        <?php foreach ($rpos_active as $rpos_w) : ?>
            <?php $rpos_v = Wallet_rules::values($rpos_w, []); ?>
            <li data-rpos-wallet-fees="<?php echo (int) $rpos_w['wallet_id']; ?>">
                <b><?php echo rpos_e((string) $rpos_w['name']); ?></b>
                <?php foreach (Wallet_store::SERVICES as $rpos_s) : ?>
                    <span class="rpos-ew-fees-one"><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_s); ?>:
                        <?php if (($rpos_v[$rpos_s . '_on'] ?? '0') !== '1') : ?>
                            <?php echo rpos_t('rpos_ewallet_fees_off'); ?>
                        <?php elseif (($rpos_v[$rpos_s . '_mode'] ?? 'percent') === 'step') : ?>
                            <?php echo rpos_t('rpos_ewallet_fees_by_steps'); ?>
                        <?php else : ?>
                            <?php echo rpos_t('rpos_ewallet_fees_line', rpos_e($rpos_v[$rpos_s . '_percent']), rpos_e($rpos_v[$rpos_s . '_minimum'])); ?>
                        <?php endif; ?>
                    </span>
                <?php endforeach; ?>
                <?php if (!empty($can_ewallets)) : ?>
                    <?php echo str_replace('<button type="button"', '<button type="button" data-rpos-dialog-width="520"', Table_list::dialog_link(rpos_url('config/wallet_fees/' . (int) $rpos_w['wallet_id']),
                        \Radiance\Lang::line('rpos_ewallet_fees_set_title', (string) $rpos_w['name']), rpos_icon('percent') . rpos_t('rpos_ewallet_fees_set'), ['submit' => \Radiance\Lang::line('rpos_ewallet_set_save')], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg')); ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
