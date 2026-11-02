<?php
/*
 * Cash count's E-wallet bar (#212; docs/study-212 screen 1), under the shift's button while the shop's switch is on and
 * the drawer's branch has a wallet: each wallet (its name and last 4 digits), Cash-in and Cash-out (whoever holds
 * "Cash-in and cash-out"), Move money (the owner or an admin; anyone else is told whose it is).
 * @var list<array> $wallets
 * @var bool $can_record
 * @var bool $can_move
 */
$rpos_dialog = static fn (string $url, string $title, string $inner, string $class, array $buttons = [], int $width = 560): string => str_replace(
    '<button type="button"', '<button type="button" data-rpos-dialog-width="' . $width . '"',
    Table_list::dialog_link($url, $title, $inner, $buttons, 'button', $class)
);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-ewallet.css')); ?>">
<div class="rpos-ew-bar" id="rpos-ewallet-bar">
    <h3 class="rpos-ew-title" id="rpos-ew-title"><?php echo rpos_icon('wallet'); ?><?php echo rpos_t('rpos_ewallet_bar_title'); ?></h3>
    <ul class="rpos-ew-chips">
        <?php foreach ($wallets as $rpos_w) : ?>
            <li class="rpos-ew-chip rpos-ew-chip-<?php echo rpos_e((string) $rpos_w['provider']); ?>"><?php echo rpos_e((string) $rpos_w['name']); ?><?php echo (string) $rpos_w['number_last4'] !== '' ? ' <span class="rpos-ew-digits">••• ' . rpos_e((string) $rpos_w['number_last4']) . '</span>' : ''; ?></li>
        <?php endforeach; ?>
    </ul>
    <div class="rpos-ew-actions">
        <?php if ($can_record) : ?>
            <?php echo $rpos_dialog(rpos_url('cashups/ewallet?kind=cash_in'), \Radiance\Lang::line('rpos_ewallet_title'), rpos_icon('arrow-down') . rpos_t('rpos_ewallet_kind_cash_in'), 'tw-btn tw-btn-primary rpos-ew-btn', [], 520); ?>
            <?php echo $rpos_dialog(rpos_url('cashups/ewallet?kind=cash_out'), \Radiance\Lang::line('rpos_ewallet_title'), rpos_icon('arrow-up') . rpos_t('rpos_ewallet_kind_cash_out'), 'tw-btn tw-btn-primary rpos-ew-btn', [], 520); ?>
        <?php endif; ?>
        <?php if ($can_move) : ?>
            <?php echo $rpos_dialog(rpos_url('cashups/ewallet_move'), \Radiance\Lang::line('rpos_ewallet_move_title'), rpos_icon('arrow-right-left') . rpos_t('rpos_ewallet_move_title'), 'tw-btn tw-btn-default rpos-ew-btn', ['submit' => \Radiance\Lang::line('rpos_ewallet_move_save')], 560); ?>
        <?php endif; ?>
    </div>
    <?php if (!$can_move) : ?>
        <p class="rpos-ew-bar-note"><?php echo rpos_t('rpos_ewallet_move_owner'); ?></p>
    <?php endif; ?>
</div>
