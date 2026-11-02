<?php
/*
 * Today's cash count (#110; owner, 2026-10-25: "gawing madali at straight forward ang pag gamit ng cash count ... isang
 * button para sa pag verify ng opening cash - shift 1 - mag hahide ito pag may record na. isang button para sa pag
 * verify ng closing cash - shift 1. ganun den para sa shift 2."), on top of the Cash count page and drawn again after
 * every opening or closing (cashups/today, the "rpos-cashup-today" event):
 *   - a shift still open from an earlier day first, with its closing button (nothing opens until it is closed);
 *   - the four buttons in order, each only when it is due: "I-verify ang opening cash - Shift n" while no shift is
 *     open and Shift n has no record yet (Shift 2 after Shift 1 is closed); "I-verify ang closing cash - Shift n"
 *     while Shift n is open; each opens its small form in the slide-over;
 *   - each shift of the day in a few words: the opening cash, when and by whom; while open what the drawer should
 *     hold now; once closed the cash counted and SHORT / OVER (worked out, never typed), and its slip.
 * Shifts are by order in the day (the first opened is Shift 1). A third shift opened from the register shows here too.
 * @var array<int, array<string, mixed>> $shifts shift number => Cashup_store::day_shifts() row + expected, short_over
 * @var int|null $next the shift whose opening is due, null while one is open
 * @var array|null $stale a shift open since an earlier day (+ its shift number)
 * @var string $today
 * @var string $stale_day
 * @var callable(string): string $time
 * @var callable(int): string $money
 * @var int|null $branch the branch whose drawer this is (#165, two branches or more), null: the shop's one drawer
 * @var array<int, string> $branches the branches the person may count (a switch when more than one)
 * @var string $ewallet_bar the E-wallet bar under the button (#212; '' while the shop's e-wallets are off)
 * @var string $ewallet_body the drawer and wallets now, and the day's cash-ins and cash-outs, under the shifts (#212)
 * @var list<array> $wallet_now what each wallet should hold now, on the open shift's card (#212)
 */
$rpos_count = max(2, $shifts === [] ? 0 : max(array_keys($shifts)));
$rpos_name = static fn (array $row, string $who): string => trim(($row[$who . '_first_name'] ?? '') . ' ' . ($row[$who . '_last_name'] ?? ''));
$rpos_big = 'tw-btn rpos-cashup-big';
$rpos_buttons = [];
if ($stale === null) {
    for ($rpos_k = 1; $rpos_k <= $rpos_count; $rpos_k++) {
        if (!isset($shifts[$rpos_k]) && $next === $rpos_k && $rpos_k <= 2) {
            $rpos_label = \Radiance\Lang::line('rpos_cashups_verify_opening', (string) $rpos_k);
            $rpos_buttons[] = str_replace('<button type="button"', '<button type="button" id="rpos-cashup-open-' . $rpos_k . '" data-rpos-dialog-width="520"', Table_list::dialog_link(
                rpos_url('cashups/opening'), $rpos_label, '<span>' . rpos_icon('lock-open') . rpos_e($rpos_label) . '</span>',
                ['submit' => \Radiance\Lang::line('rpos_cashups_verify')], 'button', $rpos_big . ' rpos-cashup-big-open'
            ));
        }
        if (isset($shifts[$rpos_k]) && $shifts[$rpos_k]['open']) {
            $rpos_label = \Radiance\Lang::line('rpos_cashups_verify_closing', (string) $rpos_k);
            $rpos_buttons[] = str_replace('<button type="button"', '<button type="button" id="rpos-cashup-close-' . $rpos_k . '" data-rpos-dialog-width="560"', Table_list::dialog_link(
                rpos_url('cashups/closing/' . (int) $shifts[$rpos_k]['cashup_id']), $rpos_label, '<span>' . rpos_icon('lock') . rpos_e($rpos_label) . '</span>',
                ['submit' => \Radiance\Lang::line('rpos_cashups_verify')], 'button', $rpos_big . ' rpos-cashup-big-close'
            ));
        }
    }
}
?>
<section class="rpos-cashup-today" id="rpos-cashup-today" aria-labelledby="rpos-cashup-today-title"
         hx-get="<?php echo rpos_e(rpos_url('cashups/today')); ?>" hx-trigger="rpos-cashup-today from:body" hx-swap="outerHTML">
    <div class="rpos-cashup-today-head">
        <h2 class="rpos-cashup-today-title" id="rpos-cashup-today-title"><?php echo rpos_t('rpos_cashups_today_title', $today); ?></h2>
        <p class="rpos-cashup-today-help"><?php echo rpos_t('rpos_cashups_today_help'); ?></p>
        <?php if (($branch ?? null) !== null) : ?>
            <?php if (count($branches) > 1) : ?>
                <form class="rpos-cashup-branch" hx-post="<?php echo rpos_e(rpos_url('cashups/choose_branch')); ?>" hx-trigger="change" hx-target="#rpos-cashup-today" hx-swap="outerHTML">
                    <label for="rpos-cashup-branch"><?php echo rpos_t('rpos_cashups_branch_choose'); ?></label>
                    <select id="rpos-cashup-branch" name="location_id" class="form-control input-sm">
                        <?php foreach ($branches as $rpos_id => $rpos_name_of) : ?>
                            <option value="<?php echo (int) $rpos_id; ?>"<?php echo (int) $rpos_id === (int) $branch ? ' selected' : ''; ?>><?php echo rpos_e($rpos_name_of); ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php else : ?>
                <p class="rpos-cashup-branch"><?php echo rpos_t('rpos_cashups_branch', rpos_e((string) ($branches[$branch] ?? ''))); ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if ($stale !== null) : ?>
        <?php $rpos_label = \Radiance\Lang::line('rpos_cashups_verify_closing_of', (string) $stale['shift'], $stale_day); ?>
        <div class="rpos-cashup-stale" role="alert">
            <p><?php echo rpos_t('rpos_cashups_stale', (string) $stale['shift'], $stale_day, $money((int) $stale['open_amount_cash']), $rpos_name($stale, 'open')); ?></p>
            <?php echo str_replace('<button type="button"', '<button type="button" id="rpos-cashup-close-stale" data-rpos-dialog-width="560"', Table_list::dialog_link(
                rpos_url('cashups/closing/' . (int) $stale['cashup_id']), $rpos_label, '<span>' . rpos_icon('lock') . rpos_e($rpos_label) . '</span>',
                ['submit' => \Radiance\Lang::line('rpos_cashups_verify')], 'button', $rpos_big . ' rpos-cashup-big-close'
            )); ?>
        </div>
    <?php endif; ?>

    <?php if ($rpos_buttons !== []) : ?>
        <div class="rpos-cashup-actions"><?php echo implode('', $rpos_buttons); ?></div>
    <?php elseif ($stale === null) : ?>
        <p class="rpos-cashup-actions-none"><?php echo rpos_t('rpos_cashups_today_done'); ?></p>
    <?php endif; ?>
<?php echo $ewallet_bar ?? ''; ?>

    <div class="rpos-cashup-shifts">
        <?php for ($rpos_k = 1; $rpos_k <= $rpos_count; $rpos_k++) : ?>
            <?php $rpos_row = $shifts[$rpos_k] ?? null; ?>
            <?php $rpos_state = $rpos_row === null ? 'none' : ($rpos_row['open'] ? 'open' : 'closed'); ?>
            <article class="rpos-cashup-shift rpos-cashup-shift-<?php echo $rpos_state; ?>" aria-labelledby="rpos-cashup-shift-<?php echo $rpos_k; ?>">
                <header class="rpos-cashup-shift-head">
                    <h3 id="rpos-cashup-shift-<?php echo $rpos_k; ?>"><?php echo rpos_t('rpos_cashups_shift', (string) $rpos_k); ?></h3>
                    <span class="rpos-cashup-chip rpos-cashup-chip-<?php echo $rpos_state === 'closed' ? 'done' : $rpos_state; ?>"><?php echo match ($rpos_state) {
                        'open' => rpos_t('rpos_cashups_state_open'),
                        'closed' => rpos_t('rpos_cashups_state_closed'),
                        default => rpos_t('rpos_cashups_state_none'),
                    }; ?></span>
                </header>
                <?php if ($rpos_row === null) : ?>
                    <p class="rpos-cashup-shift-none"><?php echo $rpos_k > 1 && (!isset($shifts[$rpos_k - 1]) || $shifts[$rpos_k - 1]['open']) ? rpos_t('rpos_cashups_shift_waits', (string) ($rpos_k - 1)) : rpos_t('rpos_cashups_shift_none'); ?></p>
                <?php else : ?>
                    <dl class="rpos-cashup-shift-lines">
                        <div>
                            <dt><?php echo rpos_t('cashups_open_amount_cash'); ?></dt>
                            <dd><b><?php echo rpos_e($money((int) $rpos_row['open_amount_cash'])); ?></b><small><?php echo rpos_t('rpos_cashups_at_by', $time((string) $rpos_row['open_date']), $rpos_name($rpos_row, 'open')); ?></small></dd>
                        </div>
                        <?php if ($rpos_row['open']) : ?>
                            <div>
                                <dt><?php echo rpos_t('rpos_cashups_expected_now'); ?></dt>
                                <dd><b><?php echo rpos_e($money((int) $rpos_row['expected'])); ?></b></dd>
                            </div>
<?php foreach ($wallet_now ?? [] as $rpos_wn) : ?>
                            <div class="rpos-ew-shift-line">
                                <dt><?php echo rpos_t('rpos_ewallet_shift_should', $rpos_wn['name']); ?></dt>
                                <dd><b><?php echo rpos_e($money($rpos_wn['expected'])); ?></b><?php if ($rpos_wn['opening'] !== null) : ?><small><?php echo rpos_t('rpos_ewallet_shift_opened_at', $money($rpos_wn['opening'])); ?></small><?php endif; ?></dd>
                            </div>
<?php endforeach; ?>
                        <?php else : ?>
                            <div>
                                <dt><?php echo rpos_t('rpos_cashups_counted'); ?></dt>
                                <dd><b><?php echo rpos_e($money((int) $rpos_row['closed_amount_cash'])); ?></b><small><?php echo rpos_t('rpos_cashups_at_by', $time((string) $rpos_row['close_date']), $rpos_name($rpos_row, 'close')); ?></small></dd>
                            </div>
                            <?php if (($rpos_row['gcash_counted'] ?? null) !== null) : ?>
                                <?php $rpos_gso = (int) ($rpos_row['gcash_short_over'] ?? 0); ?>
                                <div>
                                    <dt><?php echo rpos_t('rpos_cashups_gcash'); ?></dt>
                                    <dd><b><?php echo rpos_e($money((int) $rpos_row['gcash_counted'])); ?></b>
                                        <span class="rpos-cashup-chip rpos-cashup-chip-<?php echo $rpos_gso < 0 ? 'short' : ($rpos_gso > 0 ? 'over' : 'even'); ?>"><?php echo $rpos_gso === 0 ? rpos_t('rpos_cashups_badge_even')
                                            : ($rpos_gso < 0 ? rpos_t('rpos_cashups_badge_short') : rpos_t('rpos_cashups_badge_over')) . ' ' . rpos_e($money(abs($rpos_gso))); ?></span></dd>
                                </div>
                            <?php endif; ?>
<?php foreach ($rpos_row['wallet_closings'] ?? [] as $rpos_wc) : /* #212: each wallet counted at the closing */ ?>
                            <div class="rpos-ew-shift-line">
                                <dt><?php echo rpos_e($rpos_wc['name']); ?></dt>
                                <dd><b><?php echo rpos_e($money($rpos_wc['counted'])); ?></b>
                                    <span class="rpos-cashup-chip rpos-cashup-chip-<?php echo $rpos_wc['off'] < 0 ? 'short' : ($rpos_wc['off'] > 0 ? 'over' : 'even'); ?>"><?php echo $rpos_wc['off'] === 0 ? rpos_t('rpos_cashups_badge_even')
                                        : ($rpos_wc['off'] < 0 ? rpos_t('rpos_cashups_badge_short') : rpos_t('rpos_cashups_badge_over')) . ' ' . rpos_e($money(abs($rpos_wc['off']))); ?></span></dd>
                            </div>
<?php endforeach; ?>
                            <div>
                                <dt><?php echo rpos_t('rpos_cashups_short_over'); ?></dt>
                                <dd><?php $rpos_so = (int) $rpos_row['short_over']; ?>
                                    <span class="rpos-cashup-chip rpos-cashup-chip-<?php echo $rpos_so < 0 ? 'short' : ($rpos_so > 0 ? 'over' : 'even'); ?>"><?php echo $rpos_so === 0 ? rpos_t('rpos_cashups_badge_even')
                                        : ($rpos_so < 0 ? rpos_t('rpos_cashups_badge_short') : rpos_t('rpos_cashups_badge_over')) . ' ' . rpos_e($money(abs($rpos_so))); ?></span>
                                </dd>
                            </div>
                        <?php endif; ?>
                    </dl>
                    <?php if (!$rpos_row['open']) : ?>
                        <a class="rpos-cashup-shift-slip" href="<?php echo rpos_e(rpos_url('cashups/slip/' . (int) $rpos_row['cashup_id'])); ?>" target="_blank" rel="noopener">
                            <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_cashups_slip_print'); ?>
                        </a>
                    <?php endif; ?>
                <?php endif; ?>
            </article>
        <?php endfor; ?>
    </div>
<?php echo $ewallet_body ?? ''; ?>
</section>
