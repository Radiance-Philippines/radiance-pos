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
$rpos_any = array_filter($pieces, static fn (string $v): bool => $v !== '') !== [];
?>
<div class="rpos-cashup-reconcile" id="rpos-cashup-reconcile">
    <h4 class="rpos-cashup-reconcile-title"><?php echo rpos_t('rpos_cashups_reconcile_title'); ?></h4>
    <p class="rpos-cashup-reconcile-help"><?php echo rpos_t('rpos_cashups_reconcile_help'); ?></p>

    <?php echo $figures_html; ?>

    <details class="rpos-cashup-count" id="rpos-cashup-count"<?php echo $rpos_any ? ' open' : ''; ?>>
        <summary><?php echo rpos_t('rpos_cashups_denominations'); ?></summary>
        <p class="rpos-cashup-count-help"><?php echo rpos_t('rpos_cashups_denominations_help'); ?></p>
        <table class="rpos-cashup-count-table">
            <tbody>
                <?php foreach (Cashup_rules::DENOMINATIONS as $rpos_value) : ?>
                    <?php $rpos_id = 'denomination_' . $rpos_value; ?>
                    <tr<?php echo isset($errors[$rpos_id]) ? ' class="has-error"' : ''; ?>>
                        <th scope="row"><label for="<?php echo $rpos_id; ?>"><?php echo rpos_e($currency_symbol . Cashup_rules::denomination_label($rpos_value)); ?></label></th>
                        <td class="rpos-cashup-count-times" aria-hidden="true">&times;</td>
                        <td class="rpos-cashup-count-pieces">
                            <input type="text" name="denomination[<?php echo $rpos_value; ?>]" id="<?php echo $rpos_id; ?>" value="<?php echo rpos_e($pieces[$rpos_value] ?? ''); ?>"
                                   class="tw-input tw-input-sm" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" placeholder="0" data-rpos-cashup-denomination>
                        </td>
                        <td class="rpos-cashup-count-line" data-rpos-cashup-line="<?php echo $rpos_value; ?>"><?php echo rpos_e($lines[$rpos_value] ?? ''); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="3"><?php echo rpos_t('rpos_cashups_denomination_total'); ?></th>
                    <td class="rpos-cashup-count-line" data-rpos-cashup-count-total><?php echo rpos_e($count_total); ?></td>
                </tr>
            </tfoot>
        </table>
    </details>

    <?php if ($slip_id !== null) : ?>
        <p class="rpos-cashup-slip-links">
            <a class="tw-btn tw-btn-info tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups/slip/' . $slip_id)); ?>" target="_blank" rel="noopener">
                <span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_cashups_slip_print'); ?> (<?php echo rpos_t('rpos_cashups_slip_paper_80'); ?>)
            </a>
            <a class="tw-btn tw-btn-sm" href="<?php echo rpos_e(rpos_url('cashups/slip/' . $slip_id) . '?paper=a4'); ?>" target="_blank" rel="noopener">
                <?php echo rpos_t('rpos_cashups_slip_paper_a4'); ?>
            </a>
        </p>
    <?php endif; ?>
</div>
