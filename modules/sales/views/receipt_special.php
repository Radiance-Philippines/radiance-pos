<?php
/*
 * A receipt's lines about the special discount of a sale it did not cover every line of (#99; Sales_receipt 'special',
 * null for every other sale, which prints nothing here): what the "[SC]" after an item means, and, when those lines
 * lost their VAT, the VAT-exempt sales and the VAT exemption (RR 7-2024 Sec. 6(B)(18): the discount and the 12% VAT
 * exemption broken down; BIR's words stay English, DECISIONS Q21). Included by each receipt with $rpos_span (the label's
 * columns before the amount's) or $rpos_stack (one column: label and amount in one cell). $rpos_note_only: only the note,
 * for a receipt whose VAT breakdown already has the VAT-exempt sales and the exemption (the default receipt, #404);
 * $rpos_left: labels on the left, as the default receipt's other totals (#404).
 */
$rpos_special = $r['special'] ?? null;
if ($rpos_special === null) {
    return;
}
$rpos_rows = [[rpos_sales_line('rpos_sales_receipt_special_note', $rpos_special['code']), null]];
if ($rpos_special['vat_exempt'] && empty($rpos_note_only)) {
    $rpos_rows[] = ['VAT-Exempt Sales', $rpos_special['exempt_sales']];
    $rpos_rows[] = ['VAT Exemption', $rpos_special['exemption']];
}
$rpos_stack = $rpos_stack ?? false;
$rpos_span = (int) ($rpos_span ?? 3);
?>
<?php foreach ($rpos_rows as $rpos_i => [$rpos_label, $rpos_amount]) : ?>
    <tr class="rpos-receipt-special"<?php echo $rpos_i === 0 ? ' id="rpos-receipt-special"' : ''; ?>>
        <?php if ($rpos_amount === null) : ?>
            <td colspan="<?php echo $rpos_stack ? 1 : $rpos_span + 1; ?>" style="text-align:left;font-size:90%;"><?php echo rpos_e($rpos_label); ?></td>
        <?php elseif ($rpos_stack) : ?>
            <td style="text-align:left;"><?php echo rpos_e($rpos_label . ': ' . $rpos_amount); ?></td>
        <?php else : ?>
            <td colspan="<?php echo $rpos_span; ?>"<?php echo empty($rpos_left) ? ' class="total-value"' : ''; ?>><?php echo rpos_e($rpos_label); ?>:</td>
            <td class="total-value"><?php echo rpos_e($rpos_amount); ?></td>
        <?php endif; ?>
    </tr>
<?php endforeach; ?>
