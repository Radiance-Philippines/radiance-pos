<?php
/*
 * The recurring expenses (#167): what each one is, its category, its branch (#211; Shop-wide when none), the amount it
 * suggests (or "typed each time"), its days of the month, Edit (the form in the dialog) and Stop. Drawn again after a
 * save or a stop.
 * @var list<array<string, mixed>> $schedules Expense_schedules::all()
 * @var bool $ready the shop file has the tables
 * @var callable(int): string $money
 * @var callable(string): string $day
 */
$rpos_days = static fn (string $days): string => implode(', ', array_map(static fn (string $d): string => $d === 'last' ? \Radiance\Lang::line('rpos_expenses_recurring_last') : $d, explode(',', $days)));
?>
<section class="rpos-expense-recurring" id="rpos-expense-recurring" hx-get="<?= rpos_e(rpos_url('expenses/recurring')) ?>" hx-trigger="rpos-expense-recurring from:body" hx-swap="outerHTML"<?= $ready ? '' : ' hidden' ?>
         aria-labelledby="rpos-expense-recurring-title">
    <h2 class="rpos-expense-due-title" id="rpos-expense-recurring-title"><?= rpos_t('rpos_expenses_recurring_title') ?></h2>
    <?php if ($schedules === []) : ?>
        <p class="rpos-expense-due-help"><?= rpos_t('rpos_expenses_recurring_none') ?></p>
    <?php else : ?>
        <ul class="rpos-expense-due-list">
            <?php foreach ($schedules as $rpos_s) : ?>
                <li class="rpos-expense-due-row<?= (int) $rpos_s['active'] === 1 ? '' : ' is-off' ?>">
                    <div class="rpos-expense-due-what">
                        <b><?= rpos_e((string) $rpos_s['description']) ?></b>
                        <small><?= rpos_e((string) ($rpos_s['category_name'] ?? '')) ?> · <?= rpos_e(($rpos_s['location_id'] ?? null) === null ? \Radiance\Lang::line('rpos_expenses_branch_shop') : (string) ($rpos_s['location_name'] ?? '')) ?> · <?= rpos_t('rpos_expenses_recurring_days') ?> <?= rpos_e($rpos_days((string) $rpos_s['days'])) ?><?= (int) $rpos_s['active'] === 1 ? '' : ' · ' . rpos_t('rpos_expenses_recurring_off') ?></small>
                    </div>
                    <span class="rpos-expense-due-amount"><?= (int) $rpos_s['amount'] > 0 ? rpos_e($money((int) $rpos_s['amount'])) : rpos_t('rpos_expenses_due_amount_typed') ?></span>
                    <span class="rpos-expense-due-actions">
                        <?= Table_list::dialog_link(rpos_url('expenses/recurring_form/' . (int) $rpos_s['schedule_id']), (string) $rpos_s['description'], rpos_icon('pencil') . rpos_t('rpos_expenses_recurring_edit'),
                            ['submit' => \Radiance\Lang::line('common_submit')], 'button', 'tw-btn tw-btn-default tw-btn-sm modal-dlg') ?>
                        <?php if ((int) $rpos_s['active'] === 1) : ?>
                            <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?= rpos_e(rpos_url('expenses/recurring_stop/' . (int) $rpos_s['schedule_id'])) ?>"
                                    hx-confirm="<?= rpos_e(\Radiance\Lang::line('rpos_expenses_recurring_stop_confirm', (string) $rpos_s['description'])) ?>" hx-target="#rpos-expense-recurring" hx-swap="outerHTML"><?= rpos_icon('pause') ?><?= rpos_t('rpos_expenses_recurring_stop') ?></button>
                        <?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
