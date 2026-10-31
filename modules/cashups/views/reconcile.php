<?php
/*
 * The close form's "Check the drawer" panel (#94), under Closed Cash: the figures (views/reconcile_figures.php,
 * redrawn as the form is typed), then the optional count by denomination (P1000 ... P0.25: how many of each; each line
 * and the sum are worked out on the server as they are typed, and the sum becomes Closed Cash), and for a saved,
 * closed count the slip to print (80 mm or A4).
 * @var string $figures_html
 * @var array<int, string> $pieces denomination in centavos => how many, as typed ('' none)
 * @var array<int, string> $lines denomination => its line amount ("2,000.00"), '' none
 * @var string $count_total the count's sum ("3,409.50"), '' while nothing is counted
 * @var array<string, array{0: string, 1: list<string>}> $errors
 * @var string $currency_symbol
 * @var int|null $slip_id the saved, closed cash count (its slip), null otherwise
 */
?>
<div class="rpos-cashup-reconcile" id="rpos-cashup-reconcile">
    <h4 class="rpos-cashup-reconcile-title"><?php echo rpos_t('rpos_cashups_reconcile_title'); ?></h4>
    <p class="rpos-cashup-reconcile-help"><?php echo rpos_t('rpos_cashups_reconcile_help'); ?></p>

    <?php echo $figures_html; ?>

    <?php require __DIR__ . '/denominations.php'; ?>

    <?php if ($slip_id !== null) : ?>
        <p class="rpos-cashup-slip-links">
            <a class="tw-btn tw-btn-info tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups/slip/' . $slip_id)); ?>" target="_blank" rel="noopener">
                <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_cashups_slip_print'); ?> (<?php echo rpos_t('rpos_cashups_slip_paper_80'); ?>)
            </a>
            <a class="tw-btn tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups/slip/' . $slip_id) . '?paper=a4'); ?>" target="_blank" rel="noopener">
                <?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_cashups_slip_paper_a4'); ?>
            </a>
        </p>
    <?php endif; ?>
</div>
