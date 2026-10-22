<?php
/*
 * The payments summary under the expenses list (tabular_helper get_expenses_manage_payments_summary): one
 * "Cash: ₱100.00" line per payment type, in RadOSPOS's own markup (#report_summary .summary_row, which the Radiance
 * CSS draws as a card). Replaced (out of band) with every list request.
 * @var list<array{0: string, 1: string}> $summary payment type, amount as shown
 * @var bool $oob
 */
?>
<div id="payment_summary"<?= $oob ? ' hx-swap-oob="true"' : '' ?>>
    <?php if ($summary !== []) : ?>
    <div id="report_summary">
        <?php foreach ($summary as [$rpos_type, $rpos_amount]) : ?>
        <div class="summary_row"><?= rpos_e($rpos_type) ?>: <?= rpos_e($rpos_amount) ?></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
