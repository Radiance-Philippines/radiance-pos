<?php
/*
 * Settings > E-wallets (#212; owner, 2026-11-02: "nauso na sa pilipinas ang cash in and cash out service tapos
 * chachargean nalang"; his dialog: optional, a switch here that only the owner or an admin changes, off by default, the
 * demo on). The #210 Time clock tab's pattern: what it is; the switch "Track GCash / e-wallets", saved as it is flipped
 * (POST config/save_ewallets: a toast and this card again, out of band; a Save button only without scripts); what on
 * shows and off hides; that nothing is deleted; who may change it. While on, the shop's wallets as tiles (the whole
 * width): each its kind, name, branch and last 4 digits, what it does and its fees, its last count (when, SHORT / OVER,
 * the balance), Edit and Archive (never deleted); "Add a wallet" opens the three steps (views/wallet_form.php).
 * $ewallets_on, $can_ewallets (false while viewing as one of the shop's people, #130), $wallets (Wallet_store::wallets
 * with archived ones, each + last: its last count), $oob (a save's answer), $highlight (the wallet just saved)
 */
use Radiance\Wallets;

$rpos_on = !empty($ewallets_on);
$rpos_money = static fn (int $centavos): string => \Radiance\Money::format($centavos);
$rpos_peso = static fn (int $centavos): string => '₱' . Wallet_rules::pesos($centavos);
$rpos_fee = static function (array $service) use ($rpos_peso): string {
    return $service['mode'] === 'step'
        ? $rpos_peso((int) $service['step_fee']) . ' / ' . $rpos_peso((int) $service['step_per'])
        : Wallet_rules::percent_text((int) $service['percent']) . '%';
};
$rpos_active = array_values(array_filter($wallets ?? [], static fn (array $w): bool => (int) $w['archived'] === 0));
$rpos_archived = array_values(array_filter($wallets ?? [], static fn (array $w): bool => (int) $w['archived'] === 1));
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-ewallet.css')); ?>">
<section id="rpos-ewallets" class="rpos-time-clock rpos-ew-settings<?php echo $rpos_on ? ' is-on' : ''; ?>" aria-labelledby="rpos-ewallets-title" data-rpos-ewallets="<?php echo $rpos_on ? 'on' : 'off'; ?>"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <header class="rpos-time-clock-head">
        <?php echo rpos_module_icon('cashups', ''); ?>
        <div>
            <h3 id="rpos-ewallets-title"><?php echo rpos_t('rpos_ewallet_set_title'); ?></h3>
            <p><?php echo rpos_t('rpos_ewallet_set_lead'); ?></p>
        </div>
    </header>
    <form class="rpos-time-clock-switch-row" action="<?php echo rpos_e(rpos_url('config/save_ewallets')); ?>" method="post" accept-charset="utf-8"
          hx-post="<?php echo rpos_e(rpos_url('config/save_ewallets')); ?>" hx-trigger="change" hx-swap="none" hx-disabled-elt="find input[type=checkbox]" data-rpos-time-clock-form>
        <?php echo rpos_csrf_field(); ?>
        <label class="rpos-switch" for="<?php echo rpos_e(Wallets::SWITCH); ?>">
            <input type="checkbox" role="switch" id="<?php echo rpos_e(Wallets::SWITCH); ?>" name="<?php echo rpos_e(Wallets::SWITCH); ?>" value="1"<?php echo $rpos_on ? ' checked' : ''; ?><?php echo empty($can_ewallets) ? ' disabled' : ''; ?> aria-describedby="rpos-ewallets-explained">
            <span class="rpos-switch-track" aria-hidden="true"><span class="rpos-switch-thumb"></span></span>
            <span class="rpos-switch-label"><?php echo rpos_t('rpos_ewallet_set_switch'); ?></span>
        </label>
        <span class="rpos-time-clock-state<?php echo $rpos_on ? ' is-on' : ''; ?>"><?php echo rpos_icon($rpos_on ? 'circle-check' : 'eye-off'); ?><?php echo rpos_t($rpos_on ? 'rpos_ewallet_set_on' : 'rpos_ewallet_set_off'); ?></span>
        <?php if (!empty($can_ewallets)) : ?>
        <noscript><button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('save'); ?><?php echo rpos_t('common_submit'); ?></button></noscript>
        <?php endif; ?>
    </form>
    <?php if (empty($can_ewallets)) : ?>
    <p class="rpos-note" role="note"><?php echo rpos_t('rpos_ewallet_set_viewing'); ?></p>
    <?php endif; ?>
    <div class="rpos-time-clock-grid" id="rpos-ewallets-explained">
        <div class="rpos-time-clock-col">
            <h4><?php echo rpos_icon('circle-check'); ?><?php echo rpos_t('rpos_ewallet_set_when_on'); ?></h4>
            <ul>
                <li><?php echo rpos_t('rpos_ewallet_set_on_wallets'); ?></li>
                <li><?php echo rpos_t('rpos_ewallet_set_on_services'); ?></li>
                <li><?php echo rpos_t('rpos_ewallet_set_on_fee'); ?></li>
                <li><?php echo rpos_t('rpos_ewallet_set_on_counts'); ?></li>
                <li><?php echo rpos_t('rpos_ewallet_set_on_reading'); ?></li>
            </ul>
        </div>
        <div class="rpos-time-clock-col">
            <h4><?php echo rpos_icon('eye-off'); ?><?php echo rpos_t('rpos_ewallet_set_when_off'); ?></h4>
            <p><?php echo rpos_t('rpos_ewallet_set_off_hidden'); ?></p>
            <p class="rpos-time-clock-kept"><?php echo rpos_icon('shield-check'); ?><span><?php echo rpos_t('rpos_ewallet_set_off_kept'); ?></span></p>
        </div>
    </div>
    <p class="rpos-time-clock-who"><?php echo rpos_icon('lock'); ?><span><?php echo rpos_t('rpos_ewallet_set_who'); ?></span></p>

    <?php if ($rpos_on) : ?>
    <div class="rpos-ew-wallets" id="rpos-ew-wallets">
        <h4 class="rpos-ew-wallets-title"><?php echo rpos_icon('wallet'); ?><?php echo rpos_t('rpos_ewallet_set_wallets'); ?></h4>
        <?php if ($rpos_active === []) : ?>
            <p class="rpos-ew-wallets-none"><?php echo rpos_t('rpos_ewallet_set_none'); ?></p>
        <?php endif; ?>
        <ul class="rpos-ew-tiles" role="list">
            <?php foreach ($rpos_active as $rpos_w) : ?>
                <?php
                $rpos_last = $rpos_w['last'];
                $rpos_off = $rpos_last !== null ? (int) $rpos_last['counted'] - (int) $rpos_last['expected'] : 0;
                ?>
                <li class="rpos-ew-tile<?php echo (int) ($highlight ?? 0) === (int) $rpos_w['wallet_id'] ? ' is-new' : ''; ?>" data-rpos-wallet="<?php echo (int) $rpos_w['wallet_id']; ?>">
                    <span class="rpos-ew-chip rpos-ew-chip-<?php echo rpos_e((string) $rpos_w['provider']); ?>"><?php echo rpos_e($rpos_w['provider'] === 'other' ? (string) $rpos_w['payment_type'] : Wallet_store::PAYMENT_TYPES[$rpos_w['provider']]); ?></span>
                    <h5><?php echo rpos_e((string) $rpos_w['name']); ?></h5>
                    <p class="rpos-ew-tile-sub"><?php echo rpos_e(implode(' · ', array_filter([
                        (int) $rpos_w['location_id'] === 0 ? \Radiance\Lang::line('rpos_ewallet_set_shop_wide') : (string) $rpos_w['location_name'],
                        (string) $rpos_w['number_last4'] !== '' ? '••• ' . $rpos_w['number_last4'] : '',
                        (int) $rpos_w['partner_outlet'] === 1 ? \Radiance\Lang::line('rpos_ewallet_partner_outlet') : '',
                    ]))); ?></p>
                    <p class="rpos-ew-tile-tags">
                        <?php if ((int) $rpos_w['takes_sales'] === 1) : ?><span><?php echo rpos_t('rpos_ewallet_takes_sales', (string) $rpos_w['payment_type']); ?></span><?php endif; ?>
                        <?php foreach (Wallet_store::SERVICES as $rpos_s) : ?>
                            <?php if (Wallet_store::offers($rpos_w, $rpos_s)) : ?><span><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_s); ?> <?php echo rpos_e($rpos_fee($rpos_w['services'][$rpos_s])); ?></span><?php endif; ?>
                        <?php endforeach; ?>
                        <?php if (!Wallet_store::offers($rpos_w, 'cash_in') && !Wallet_store::offers($rpos_w, 'cash_out')) : ?><span><?php echo rpos_t('rpos_ewallet_set_no_services'); ?></span><?php endif; ?>
                    </p>
                    <?php if ($rpos_last !== null) : ?>
                        <p class="rpos-ew-tile-last"><span><?php echo rpos_t('rpos_ewallet_set_last', date(\Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i A'), strtotime((string) $rpos_last['counted_at']) ?: 0)); ?></span>
                            <span class="rpos-cashup-chip rpos-cashup-chip-<?php echo $rpos_off < 0 ? 'short' : ($rpos_off > 0 ? 'over' : 'even'); ?>"><?php echo $rpos_off === 0 ? rpos_t('rpos_cashups_badge_even') : ($rpos_off < 0 ? rpos_t('rpos_cashups_badge_short') : rpos_t('rpos_cashups_badge_over')) . ' ' . rpos_e($rpos_money(abs($rpos_off))); ?></span>
                            <b><?php echo rpos_e($rpos_money((int) $rpos_last['counted'])); ?></b></p>
                    <?php endif; ?>
                    <div class="rpos-ew-tile-actions">
                        <?php echo str_replace('<button type="button"', '<button type="button" data-rpos-dialog-width="640"', Table_list::dialog_link(rpos_url('config/wallet/' . (int) $rpos_w['wallet_id']), \Radiance\Lang::line('rpos_ewallet_set_edit_title', (string) $rpos_w['name']),
                            rpos_icon('pencil') . rpos_t('rpos_ewallet_set_edit'), [], 'button', 'tw-btn tw-btn-default tw-btn-sm')); ?>
                        <?php if (!empty($can_ewallets)) : ?>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('config/archive_wallet/' . (int) $rpos_w['wallet_id'])); ?>" hx-vals='{"archived": "1"}' hx-swap="none" hx-disabled-elt="this"
                                hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('rpos_ewallet_set_archive_confirm', (string) $rpos_w['name'])); ?>"><?php echo rpos_icon('archive'); ?><?php echo rpos_t('rpos_ewallet_set_archive'); ?></button>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
            <?php if (!empty($can_ewallets)) : ?>
            <li class="rpos-ew-tile rpos-ew-tile-add">
                <?php echo str_replace('<button type="button"', '<button type="button" data-rpos-dialog-width="640" id="rpos-ew-add"', Table_list::dialog_link(rpos_url('config/wallet/0'), \Radiance\Lang::line('rpos_ewallet_set_add'),
                    rpos_icon('plus') . rpos_t('rpos_ewallet_set_add'), [], 'button', 'tw-btn tw-btn-primary')); ?>
                <p><?php echo rpos_t('rpos_ewallet_set_add_help'); ?></p>
            </li>
            <?php endif; ?>
        </ul>
        <?php if ($rpos_archived !== []) : ?>
            <details class="rpos-ew-archived">
                <summary><?php echo rpos_t('rpos_ewallet_set_archived_list', (string) count($rpos_archived)); ?></summary>
                <ul role="list">
                    <?php foreach ($rpos_archived as $rpos_w) : ?>
                        <li><span><?php echo rpos_e((string) $rpos_w['name']); ?></span>
                            <?php if (!empty($can_ewallets)) : ?>
                            <button type="button" class="tw-btn tw-btn-default tw-btn-xs" hx-post="<?php echo rpos_e(rpos_url('config/archive_wallet/' . (int) $rpos_w['wallet_id'])); ?>" hx-vals='{"archived": "0"}' hx-swap="none" hx-disabled-elt="this"><?php echo rpos_icon('archive-restore'); ?><?php echo rpos_t('rpos_ewallet_set_restore'); ?></button>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</section>
