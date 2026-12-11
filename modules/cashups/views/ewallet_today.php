<?php
/*
 * Cash count's e-wallets (#212; docs/study-212 screen 1), under today's shifts while the shop's switch is on and the
 * drawer's branch has a wallet (its bar, views/ewallet_bar.php, sits under the shift's button): the drawer now and each
 * wallet now, line by line (on a phone one line each, the amount and "Lines"); the day's cash-ins, cash-outs and moves
 * (voided ones struck through with their reason; on a phone compact cards).
 * @var list<array> $wallets
 * @var list<array{wallet: array, lines: array}> $cards
 * @var array|null $drawer Cashup_store::reconcile() of the open shift, null while none is open
 * @var list<array> $entries Wallet_store::entries() of today
 * @var bool $can_record
 * @var bool $can_move
 * @var bool $can_void
 */
$rpos_dialog = static fn (string $url, string $title, string $inner, string $class, array $buttons = [], int $width = 560): string => str_replace(
    '<button type="button"', '<button type="button" data-rpos-dialog-width="' . $width . '"',
    Table_list::dialog_link($url, $title, $inner, $buttons, 'button', $class)
);
$rpos_live = array_values(array_filter($entries, static fn (array $e): bool => $e['voided_at'] === null && in_array($e['kind'], Wallet_store::SERVICES, true)));
$rpos_fees = array_sum(array_map(static fn (array $e): int => (int) $e['fee'], $rpos_live));
$rpos_invoice = static fn (array $e): string => $e['sale_id'] === null ? '—' : ($e['invoice_no'] !== null ? str_pad((string) $e['invoice_no'], 9, '0', STR_PAD_LEFT) : 'POS ' . (int) $e['sale_id']);
$rpos_ref = static fn (array $e): string => (string) $e['reference'] === '' ? '—' : '…' . substr((string) $e['reference'], -7);
$rpos_who = static fn (array $e): string => trim((string) ($e['first_name'] ?? '') . ' ' . (string) ($e['last_name'] ?? ''));
$rpos_fee_paid = static fn (array $e): string => (string) $e['fee_paid'] === '' ? '—' : ((string) $e['fee_paid'] === Wallet_store::FEE_WALLET ? (string) $e['payment_type'] : \Radiance\Lang::line('rpos_ewallet_paid_cash'));
$rpos_amount = static fn (array $e): string => $money((int) (in_array($e['kind'], Wallet_store::SERVICES, true) ? $e['amount'] : abs((int) $e['wallet_delta'])));
?>
<section class="rpos-ew" id="rpos-ewallet" aria-label="<?php echo rpos_t('rpos_ewallet_bar_title'); ?>">
    <div class="rpos-ew-cards">
        <?php if ($drawer !== null) : ?>
            <article class="rpos-ew-card rpos-ew-card-drawer" aria-labelledby="rpos-ew-drawer-title">
                <header class="rpos-ew-card-head">
                    <h4 id="rpos-ew-drawer-title"><?php echo rpos_icon('banknote'); ?><?php echo rpos_t('rpos_ewallet_drawer_now'); ?></h4>
                </header>
                <details class="rpos-ew-lines" data-rpos-ew-lines>
                    <summary><span><?php echo rpos_t('rpos_cashups_expected_now'); ?></span><b><?php echo rpos_e($money((int) $drawer['expected'])); ?></b><span class="rpos-ew-lines-toggle"><?php echo rpos_t('rpos_ewallet_lines'); ?></span></summary>
                    <table class="rpos-cashup-sum">
                        <tbody>
                            <tr><th scope="row"><?php echo rpos_t('cashups_open_amount_cash'); ?></th><td><?php echo rpos_e($money((int) $drawer['opening'])); ?></td></tr>
                            <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">+</span> <?php echo rpos_t('rpos_ewallet_drawer_sales'); ?></th><td><?php echo rpos_e($money((int) $drawer['cash_sales'])); ?></td></tr>
                            <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&minus;</span> <?php echo rpos_t('rpos_cashups_cash_refunds'); ?></th><td><?php echo rpos_e($money((int) $drawer['cash_refunds'])); ?></td></tr>
                            <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&plusmn;</span> <?php echo rpos_t('cashups_transfer_amount_cash'); ?></th><td><?php echo rpos_e($signed((int) $drawer['transfer'])); ?></td></tr>
                            <tr><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&minus;</span> <?php echo rpos_t('rpos_cashups_cash_expenses'); ?></th><td><?php echo rpos_e($money((int) $drawer['cash_expenses'])); ?></td></tr>
                            <tr class="rpos-ew-new"><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">&plusmn;</span> <?php echo rpos_t('rpos_ewallet_drawer_line'); ?></th><td><?php echo rpos_e($signed((int) $drawer['wallet_cash'])); ?></td></tr>
                            <tr class="rpos-cashup-expected"><th scope="row"><span class="rpos-cashup-op" aria-hidden="true">=</span> <?php echo rpos_t('rpos_cashups_expected_now'); ?></th><td><?php echo rpos_e($money((int) $drawer['expected'])); ?></td></tr>
                        </tbody>
                    </table>
                    <p class="rpos-ew-card-note"><?php echo rpos_t('rpos_ewallet_drawer_note'); ?></p>
                </details>
            </article>
        <?php endif; ?>
        <?php foreach ($cards as ['wallet' => $rpos_ww, 'lines' => $rpos_wl]) : ?>
            <article class="rpos-ew-card" aria-labelledby="rpos-ew-w-<?php echo (int) $rpos_ww['wallet_id']; ?>">
                <header class="rpos-ew-card-head">
                    <h4 id="rpos-ew-w-<?php echo (int) $rpos_ww['wallet_id']; ?>"><?php echo rpos_icon('smartphone'); ?><?php echo rpos_e((string) $rpos_ww['name']); ?></h4>
                    <p><?php echo rpos_e(implode(' · ', array_filter([
                        (string) $rpos_ww['number_last4'] !== '' ? '••• ' . $rpos_ww['number_last4'] : '',
                        (int) $rpos_ww['takes_sales'] === 1 ? \Radiance\Lang::line('rpos_ewallet_takes_sales', (string) $rpos_ww['payment_type']) : '',
                        Wallet_store::offers($rpos_ww, 'cash_in') || Wallet_store::offers($rpos_ww, 'cash_out') ? \Radiance\Lang::line('rpos_ewallet_does_services') : '',
                        (int) $rpos_ww['partner_outlet'] === 1 ? \Radiance\Lang::line('rpos_ewallet_partner_outlet') : '',
                    ]))); ?></p>
                </header>
                <details class="rpos-ew-lines" data-rpos-ew-lines>
                    <summary><span><?php echo rpos_t('rpos_ewallet_line_expected', (string) $rpos_ww['payment_type']); ?></span><b><?php echo rpos_e($money((int) $rpos_wl['expected'])); ?></b><span class="rpos-ew-lines-toggle"><?php echo rpos_t('rpos_ewallet_lines'); ?></span></summary>
                    <?php require __DIR__ . '/wallet_lines.php'; ?>
                </details>
            </article>
        <?php endforeach; ?>
    </div>

    <div class="rpos-ew-today">
        <header class="rpos-ew-today-head">
            <h4><?php echo rpos_icon('history'); ?><?php echo rpos_t('rpos_ewallet_today_title'); ?></h4>
            <p><?php echo rpos_t('rpos_ewallet_today_sum', (string) count($rpos_live), $money($rpos_fees)); ?></p>
        </header>
        <?php if ($entries === []) : ?>
            <p class="rpos-ew-today-none"><?php echo rpos_t('rpos_ewallet_today_none'); ?></p>
        <?php else : ?>
            <div class="rpos-ew-table-wrap">
                <table class="rpos-ew-table">
                    <thead>
                        <tr>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_col_time'); ?></th>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_col_kind'); ?></th>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_col_wallet'); ?></th>
                            <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_col_amount'); ?></th>
                            <th scope="col" class="rpos-ew-num"><?php echo rpos_t('rpos_ewallet_fee'); ?></th>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_col_fee_paid'); ?></th>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_col_reference'); ?></th>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_invoice'); ?></th>
                            <th scope="col"><?php echo rpos_t('rpos_ewallet_col_by'); ?></th>
                            <th scope="col"><span class="tw-sr-only"><?php echo rpos_t('rpos_ewallet_col_actions'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $rpos_e) : ?>
                            <?php $rpos_void = $rpos_e['voided_at'] !== null; ?>
                            <tr class="<?php echo $rpos_void ? 'is-void' : ''; ?>">
                                <td><?php echo rpos_e($time((string) $rpos_e['created_at'])); ?></td>
                                <td><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_e['kind']); ?></td>
                                <td><?php echo rpos_e((string) $rpos_e['wallet_name']); ?></td>
                                <td class="rpos-ew-num"><?php echo rpos_e($rpos_amount($rpos_e)); ?></td>
                                <td class="rpos-ew-num"><?php echo rpos_e($money((int) $rpos_e['fee'])); ?></td>
                                <td><?php echo rpos_e($rpos_fee_paid($rpos_e)); ?></td>
                                <td><?php echo rpos_e($rpos_ref($rpos_e)); ?></td>
                                <td><?php echo $rpos_void ? '<span class="rpos-ew-voided">' . rpos_t('rpos_ewallet_voided_reason', (string) $rpos_e['void_reason']) . '</span>' : rpos_e($rpos_invoice($rpos_e)); ?></td>
                                <td><?php echo rpos_e($rpos_who($rpos_e)); ?></td>
                                <td class="rpos-ew-row-actions">
                                    <?php if (!$rpos_void && in_array($rpos_e['kind'], Wallet_store::SERVICES, true)) : ?>
                                        <a class="rpos-ew-icon-btn" href="<?php echo rpos_e(rpos_url('cashups/ewallet_slip/' . (int) $rpos_e['entry_id'])); ?>" target="_blank" rel="noopener" title="<?php echo rpos_t('rpos_ewallet_print_slip'); ?>" aria-label="<?php echo rpos_t('rpos_ewallet_print_slip'); ?>"><span class="glyphicon glyphicon-print" aria-hidden="true"></span></a>
                                    <?php endif; ?>
                                    <?php if (!$rpos_void && $can_void && in_array($rpos_e['kind'], Wallet_store::SERVICES, true) && $rpos_e['cashup_id'] !== null && $open !== null && (int) $rpos_e['cashup_id'] === (int) $open['cashup_id']) : ?>
                                        <?php echo $rpos_dialog(rpos_url('cashups/ewallet_void/' . (int) $rpos_e['entry_id']), \Radiance\Lang::line('rpos_ewallet_void_title'), rpos_icon('ban') . rpos_t('rpos_ewallet_void'), 'tw-btn tw-btn-default tw-btn-xs rpos-ew-void-btn', ['submit' => \Radiance\Lang::line('rpos_ewallet_void')], 480); ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <ul class="rpos-ew-cardlist">
                <?php foreach ($entries as $rpos_e) : ?>
                    <?php $rpos_void = $rpos_e['voided_at'] !== null; ?>
                    <li class="<?php echo $rpos_void ? 'is-void' : ''; ?>">
                        <b><?php echo rpos_t('rpos_ewallet_kind_' . $rpos_e['kind']); ?> <?php echo rpos_e($rpos_amount($rpos_e)); ?><?php echo (int) $rpos_e['fee'] > 0 ? ' · ' . rpos_t('rpos_ewallet_card_fee', $money((int) $rpos_e['fee'])) : ''; ?></b>
                        <span><?php echo rpos_e(implode(' · ', array_filter([$time((string) $rpos_e['created_at']),
                            $rpos_void ? \Radiance\Lang::line('rpos_ewallet_voided_reason', (string) $rpos_e['void_reason']) : ((string) $rpos_e['fee_paid'] !== '' ? \Radiance\Lang::line('rpos_ewallet_card_paid', $rpos_fee_paid($rpos_e)) : ''),
                            !$rpos_void && $rpos_e['sale_id'] !== null ? \Radiance\Lang::line('rpos_ewallet_card_invoice', $rpos_invoice($rpos_e)) : '']))); ?></span>
                        <?php if (!$rpos_void && $can_void && in_array($rpos_e['kind'], Wallet_store::SERVICES, true) && $rpos_e['cashup_id'] !== null && $open !== null && (int) $rpos_e['cashup_id'] === (int) $open['cashup_id']) : ?>
                            <?php echo $rpos_dialog(rpos_url('cashups/ewallet_void/' . (int) $rpos_e['entry_id']), \Radiance\Lang::line('rpos_ewallet_void_title'), rpos_icon('ban') . rpos_t('rpos_ewallet_void'), 'tw-btn tw-btn-default tw-btn-sm rpos-ew-void-btn', ['submit' => \Radiance\Lang::line('rpos_ewallet_void')], 480); ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="rpos-ew-card-note"><?php echo rpos_t('rpos_ewallet_today_note'); ?></p>
    </div>
</section>
