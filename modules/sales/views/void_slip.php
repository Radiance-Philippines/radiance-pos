<?php
/*
 * The VOID document of a voided sale (#97; RMO 24-2023 Annex F: "Void, cancel, refund and return documents must be with
 * Serial No. ... different from the SN series of SI/OR" and "reflect the reference number of the SI/OR being
 * adjusted"), on the receipt printer's paper: the shop as BIR registered it, VOID and its number (the BIR machine's VOID
 * number; a shop without a machine: the void record's own number), REPRINT with when on every print after the first
 * (RR 7-2024 Sec. 6(B)(20)), the invoice it voids, the sale's date and amount, why, who and when, and RR 7-2024's
 * phrase for a document that is not an invoice. BIR's words stay English in both languages (DECISIONS Q21).
 */
$s = $slip;
$v = $s['void'];
$at = static fn (?string $time): string => $time === null || $time === '' ? '—' : date($s['date_format'], strtotime($time) ?: 0);
$btn = 'tw-btn tw-btn-info tw-btn-sm touch:tw-py-[11px] phone:tw-block phone:tw-w-full phone:tw-px-1.5';
$number = $v === null ? '—' : ($v['number'] !== null ? 'VOID No. ' . Bir_machines::number((int) $v['number']) : \Radiance\Lang::line('rpos_void_record_no', (string) $v['void_id']));
$reason = $v !== null && $v['reason_code'] !== null
    ? \Radiance\Lang::line('rpos_void_reason_' . $v['reason_code']) . ($v['reason_text'] !== '' ? ': ' . $v['reason_text'] : '')
    : \Radiance\Lang::line('rpos_void_reason_none');
$lines = [
    [\Radiance\Lang::line('rpos_void_slip_voids'), $s['reference'] . ($s['reference'] !== 'POS ' . (int) $s['sale']['sale_id'] ? ' (POS ' . (int) $s['sale']['sale_id'] . ')' : '')],
    [\Radiance\Lang::line('rpos_void_slip_sale_date'), $at((string) $s['sale']['sale_time'])],
    [\Radiance\Lang::line('rpos_void_slip_amount'), $s['amount'] !== '' ? $s['amount'] : '—'],
    [\Radiance\Lang::line('rpos_void_reason_label'), $reason],
    [\Radiance\Lang::line('rpos_void_slip_by'), $v !== null ? ($v['voided_by_name'] !== '' ? $v['voided_by_name'] : '#' . $v['voided_by']) : '—'],
    [\Radiance\Lang::line('rpos_void_slip_at'), $at($v['voided_at'] ?? null)],
];
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sales.css'); ?>">

<div class="rpos-receipt-page" id="rpos-receipt-page" data-rpos-direct-failed="<?php echo rpos_t('common_direct_print_failed'); ?>" data-rpos-direct-reasons="<?php echo rpos_e((string) json_encode(['usb_held' => \Radiance\Lang::line('common_direct_print_usb_held'), 'usb_busy' => \Radiance\Lang::line('common_direct_print_usb_busy'), 'no_bluetooth' => \Radiance\Lang::line('common_direct_print_no_bluetooth'), 'serial_open' => \Radiance\Lang::line('common_direct_print_serial_open')], JSON_UNESCAPED_UNICODE)); ?>" data-print-after-sale="0" data-autoreturn="0" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <div class="print_hide phone:tw-mx-2 phone:tw-mb-3 phone:tw-flex phone:tw-flex-wrap phone:tw-gap-2 phone:[&>a]:tw-flex-[1_1_30%]" id="control_buttons" style="text-align:right">
        <a href="#" data-print><div class="<?php echo $btn; ?>" id="show_print_button"><span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?></div></a>
        <a href="<?php echo rpos_e(rpos_url('sales/receipt/' . (int) $s['sale']['sale_id'])); ?>" class="<?php echo $btn; ?>" id="show_receipt_button"><span class="glyphicon glyphicon-usd">&nbsp;</span><?php echo rpos_t('sales_show_receipt'); ?></a>
        <a href="<?php echo rpos_url('sales/manage'); ?>" class="<?php echo $btn; ?>" id="show_takings_button"><span class="glyphicon glyphicon-list-alt">&nbsp;</span><?php echo rpos_t('sales_takings'); ?></a>
    </div>

    <div class="phone:tw-px-3">
        <div class="radiance-printer">
            <div class="radiance-printer-head print_hide" aria-hidden="true"><span class="radiance-printer-led"></span><span class="radiance-printer-slit"></span></div>
            <div class="radiance-printer-feed">
                <div id="receipt_wrapper" class="rpos-void-slip" style="font-size:<?php echo (int) $s['font_size']; ?>px">
                    <div id="receipt_header">
                        <div id="company_name"><?php echo rpos_e($s['name']); ?></div>
                        <?php if ($s['trade_name'] !== '') : ?>
                            <div><?php echo rpos_e($s['trade_name']); ?></div>
                        <?php endif; ?>
                        <div id="company_address"><?php echo rpos_e($s['address']); ?></div>
                        <?php if ($s['tin'] !== '') : ?>
                            <div id="vat_reg_tin"><?php echo rpos_e($s['tin_label'] . ': ' . $s['tin']); ?></div>
                        <?php endif; ?>
                        <?php if ($v !== null && $v['machine_name'] !== null) : ?>
                            <div id="min">MIN: <?php echo rpos_e((string) $v['machine_min']); ?></div>
                            <div id="sn">SN: <?php echo rpos_e((string) $v['machine_serial']); ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="rpos-void-slip-title">VOID</div>
                    <div class="rpos-void-slip-number" id="void_number"><?php echo rpos_e($number); ?></div>
                    <?php if ($s['reprint'] !== null) : ?>
                        <div class="rpos-void-slip-reprint" id="void_reprint">REPRINT <?php echo rpos_e($s['reprint']); ?></div>
                    <?php endif; ?>
                    <dl class="rpos-void-slip-lines">
                        <?php foreach ($lines as [$label, $value]) : ?>
                            <div><dt><?php echo rpos_e($label); ?></dt><dd><?php echo rpos_e($value); ?></dd></div>
                        <?php endforeach; ?>
                        <?php if ($v !== null && $v['machine_name'] !== null) : ?>
                            <div><dt><?php echo rpos_t('rpos_void_slip_machine'); ?></dt><dd><?php echo rpos_e((string) $v['machine_name']); ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <p class="rpos-void-slip-final"><?php echo rpos_t('rpos_void_final'); ?></p>
                    <p class="rpos-void-slip-phrase"><strong>THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAX.</strong></p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php echo $dialog_html ?? ''; ?>

<script src="<?php echo rpos_asset('js/rpos-escpos.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-printer.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>
