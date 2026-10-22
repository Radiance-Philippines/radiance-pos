<?php
/*
 * The payments summary under Daily Sales (tabular_helper get_sales_manage_payments_summary): each payment type's
 * amount (paid less refunds), gift cards as one, then the total; a plain row of figures as under the reports
 * (owner, 2026-10-21). Shown once the list has rows, as RadOSPOS fills it on load. Replaced (out of band) with
 * every list request.
 */
use Radiance\Pos\Num;

?>
<div id="payment_summary"<?php echo $oob ? ' hx-swap-oob="true"' : ''; ?>>
    <?php if ($summary['rows'] !== []) : ?>
        <div id="report_summary" class="radiance-report-stats">
            <?php foreach ($summary['rows'] as [$type, $amount]) : ?>
                <div class="radiance-stat"><span class="radiance-stat-label"><?php echo rpos_e($type); ?></span><span class="radiance-stat-value"><?php echo rpos_e($display->currency(Num::scaled($amount, 2))); ?></span></div>
            <?php endforeach; ?>
            <div class="radiance-stat"><span class="radiance-stat-label"><?php echo rpos_t('sales_total'); ?></span><span class="radiance-stat-value" id="rpos-takings-total"><?php echo rpos_e($display->currency(Num::scaled($summary['total'], 2))); ?></span></div>
        </div>
    <?php endif; ?>
</div>
