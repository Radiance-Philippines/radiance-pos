<?php
/*
 * "Expenses due" (#167): each due day of a recurring expense not recorded or skipped yet, oldest first. Record opens
 * the expense form filled in from it (the real amount is typed there); Skip lets the day go. Drawn again after either
 * (the "rpos-expense-due" event). Nothing is shown while nothing is due.
 * @var list<array{schedule: array, due_date: string}> $due
 * @var callable(int): string $money
 * @var callable(string): string $day
 */
?>
<section class="rpos-expense-due" id="rpos-expense-due" hx-get="<?= rpos_e(rpos_url('expenses/due')) ?>" hx-trigger="rpos-expense-due from:body" hx-swap="outerHTML"<?= $due === [] ? ' hidden' : '' ?>
         aria-labelledby="rpos-expense-due-title">
    <?php if ($due !== []) : ?>
        <h2 class="rpos-expense-due-title" id="rpos-expense-due-title"><?= rpos_t('rpos_expenses_due_title', (string) count($due)) ?></h2>
        <p class="rpos-expense-due-help"><?= rpos_t('rpos_expenses_due_help') ?></p>
        <ul class="rpos-expense-due-list">
            <?php foreach ($due as $rpos_due) : ?>
                <?php $rpos_s = $rpos_due['schedule']; $rpos_text = Expense_schedules::expense_description($rpos_s, $rpos_due['due_date']); ?>
                <li class="rpos-expense-due-row<?= $rpos_due['due_date'] < date('Y-m-d') ? ' is-late' : '' ?>">
                    <div class="rpos-expense-due-what">
                        <b><?= rpos_e((string) $rpos_s['description']) ?></b>
                        <small><?= rpos_t('rpos_expenses_due_on', $day($rpos_due['due_date'])) ?> · <?= rpos_e((string) ($rpos_s['category_name'] ?? '')) ?></small>
                    </div>
                    <span class="rpos-expense-due-amount"><?= (int) $rpos_s['amount'] > 0 ? rpos_e($money((int) $rpos_s['amount'])) : rpos_t('rpos_expenses_due_amount_typed') ?></span>
                    <span class="rpos-expense-due-actions">
                        <?= Table_list::dialog_link(
                            rpos_url('expenses/view') . '?schedule=' . (int) $rpos_s['schedule_id'] . '&due=' . rawurlencode($rpos_due['due_date']),
                            $rpos_text,
                            rpos_icon('wallet') . rpos_t('rpos_expenses_due_record'),
                            ['submit' => \Radiance\Lang::line('common_submit')],
                            'button',
                            'tw-btn tw-btn-primary tw-btn-sm modal-dlg'
                        ) ?>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?= rpos_e(rpos_url('expenses/skip_due')) ?>"
                                hx-vals='<?= rpos_e((string) json_encode(['schedule_id' => (int) $rpos_s['schedule_id'], 'due_date' => $rpos_due['due_date']])) ?>'
                                hx-confirm="<?= rpos_e(\Radiance\Lang::line('rpos_expenses_due_skip_confirm', $rpos_text)) ?>" hx-target="#rpos-expense-due" hx-swap="outerHTML"><?= rpos_icon('skip-forward') ?><?= rpos_t('rpos_expenses_due_skip') ?></button>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
