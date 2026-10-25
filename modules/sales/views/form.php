<?php
/*
 * The Update dialog of a saved sale (RadOSPOS views/sales/form.php, drawn as radiance-float.js leaves it: floating
 * labels inside the fields, captions above the payment rows): Sale # (the receipt), the date, the invoice number
 * (invoices on; "Send Invoice" when the customer has an email and the shop sends mail), a new payment while a
 * balance is due, each payment's type and refund type (amounts read-only; a gift card keeps its type), the customer
 * and the employee (type to search), the special-discount buyer the sale keeps (its ID number, name and TIN, to
 * correct a typo; #85), the comment. Submit saves; Delete / Restore sit in the dialog's footer
 * (public/js/rpos-sales-manage.js). A problem comes back as this form with the messages in #error_message_box.
 */
use Radiance\Pos\Payment;
use Radiance\Pos\Schema;

$sale = $form['sale'];
$sale_id = (int) $sale['sale_id'];
$action = rpos_url('sales/save/' . $sale_id);
$sent = static fn (string $name, string $stored): string => is_string($posted[$name] ?? null) ? $posted[$name] : $stored;
$money = static fn (string $amount): string => '<div class="input-group tw-input-group tw-input-group-sm">'
    . ($currency_after ? '' : '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>')
    . $amount
    . ($currency_after ? '<span class="tw-input-group-addon tw-input-group-addon-sm"><b>' . rpos_e($currency_symbol) . '</b></span>' : '')
    . '</div>';
/* a select of payment types; $current is always among the options, so a type the shop no longer offers stays */
$select = static function (string $name, string $id, array $options, string $current): string {
    if ($current !== '' && !isset($options[$current])) {
        $options = [$current => $current] + $options;
    }
    $html = '<select name="' . rpos_e($name) . '" id="' . rpos_e($id) . '" class="tw-input">';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . rpos_e((string) $value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . rpos_e((string) $label) . '</option>';
    }

    return $html . '</select>';
};
$date_value = $sent('date', date($date_format, strtotime((string) $sale['sale_time']) ?: 0));
$balance = $form['balance_due'];
?>
<div id="sales_edit_wrap" data-rpos-dialog-default="submit">
<div id="required_fields_message"><?php echo rpos_t('common_fields_required_message'); ?></div>

<ul id="error_message_box" class="error_message_box"<?php echo $errors === [] ? ' hidden' : ''; ?>>
    <?php foreach (array_unique($errors) as $message) : ?>
        <li><label class="has-error"><?php echo rpos_e($message); ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?php echo rpos_e($action); ?>" id="sales_edit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
      hx-post="<?php echo rpos_e($action); ?>" hx-target="#sales_edit_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog"
      data-rpos-dialog-form data-rpos-sales-edit
      data-confirm-delete="<?php echo rpos_t('sales_confirm_delete'); ?>" data-confirm-restore="<?php echo rpos_t('sales_confirm_restore'); ?>">
    <?php echo rpos_csrf_field(); ?>
    <input type="hidden" name="rpos_action" value="submit" data-rpos-action>
    <fieldset id="sale_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
            <label for="receipt_number" class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('sales_receipt_number'); ?></label>
            <a href="<?php echo rpos_e(rpos_url('sales/receipt/' . $sale_id)); ?>" target="_blank" class="tw-form-label tw-col-8" id="receipt_number" style="text-align:left">POS <?php echo $sale_id; ?></a>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <input type="text" name="date" id="date" value="<?php echo rpos_e($date_value); ?>" class="datetime tw-input tw-input-sm" placeholder=" " autocomplete="off" spellcheck="false">
                <label for="date" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('sales_date'); ?></label>
            </div>
        </div>

        <?php if ($invoice_enable) : ?>
            <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
                <div class="tw-col-8 rf-host">
                    <input type="text" name="invoice_number" id="invoice_number" value="<?php echo rpos_e($sent('invoice_number', (string) ($sale['invoice_number'] ?? ''))); ?>" class="tw-input tw-input-sm" placeholder=" " maxlength="32">
                    <label for="invoice_number" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('sales_invoice_number'); ?></label>
                </div>
                <?php if (!empty($sale['invoice_number']) && $sale['customer_id'] !== null && $form['customer_email'] !== '' && $can_mail) : ?>
                    <div class="tw-col-8 rpos-send-invoice">
                        <button type="button" class="tw-btn tw-btn-link tw-btn-sm" id="send_invoice" hx-post="<?php echo rpos_e(rpos_url('sales/send_pdf/' . $sale_id . '/invoice')); ?>" hx-swap="none"
                                hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('sales_invoice_confirm') . ' ' . $form['customer_email']); ?>"><?php echo rpos_t('sales_send_invoice'); ?></button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$balance->is_zero()) : ?>
            <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
                <label for="payment_types_new" class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('sales_payment'); ?></label>
                <div class="tw-col-4">
                    <?php echo $select('payment_type_new', 'payment_types_new', $new_options, $sent('payment_type_new', Sales_edit::UNASSIGNED)); ?>
                </div>
                <div class="tw-col-4">
                    <?php echo $money('<input type="text" name="payment_amount_new" id="payment_amount_new" value="' . rpos_e($sent('payment_amount_new', $display->currency_no_money($balance))) . '" class="tw-input tw-input-sm" inputmode="decimal" aria-label="' . rpos_t('sales_payment') . '">'); ?>
                </div>
            </div>
        <?php endif; ?>

        <?php foreach ($form['payments'] as $i => $row) : ?>
            <?php
            $type = (string) $row['payment_type'];
            $is_card = str_contains($type, Payment::GIFT_CARD);
            $amount = $display->currency_no_money(Schema::num('sales_payments', 'payment_amount', $row['payment_amount']));
            $refund = $display->currency_no_money(Schema::num('sales_payments', 'cash_refund', $row['cash_refund']));
            ?>
            <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
                <label for="payment_types_<?php echo $i; ?>" class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('sales_payment'); ?></label>
                <div class="tw-col-4">
                    <input type="hidden" name="payment_id_<?php echo $i; ?>" value="<?php echo (int) $row['payment_id']; ?>">
                    <?php if ($is_card) : ?>
                        <input type="text" name="payment_type_<?php echo $i; ?>" id="payment_types_<?php echo $i; ?>" value="<?php echo rpos_e($type); ?>" class="tw-input tw-input-sm" readonly>
                    <?php else : ?>
                        <?php echo $select('payment_type_' . $i, 'payment_types_' . $i, $options, $sent('payment_type_' . $i, $type)); ?>
                    <?php endif; ?>
                </div>
                <div class="tw-col-4">
                    <?php echo $money('<input type="text" name="payment_amount_' . $i . '" id="payment_amount_' . $i . '" value="' . rpos_e($amount) . '" class="tw-input tw-input-sm" readonly aria-label="' . rpos_t('sales_payment') . '">'); ?>
                </div>
            </div>

            <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption">
                <label for="refund_types_<?php echo $i; ?>" class="tw-form-label tw-col-3 rf-caption-label"><?php echo rpos_t('sales_refund'); ?></label>
                <div class="tw-col-4">
                    <?php if ($is_card) : ?>
                        <input type="text" name="refund_type_<?php echo $i; ?>" id="refund_types_<?php echo $i; ?>" value="<?php echo rpos_e(Payment::CASH); ?>" class="tw-input tw-input-sm" readonly>
                    <?php else : ?>
                        <?php echo $select('refund_type_' . $i, 'refund_types_' . $i, $options, $sent('refund_type_' . $i, Payment::CASH)); ?>
                    <?php endif; ?>
                </div>
                <div class="tw-col-4">
                    <?php echo $money('<input type="text" name="refund_amount_' . $i . '" id="refund_amount_' . $i . '" value="' . rpos_e($refund) . '" class="tw-input tw-input-sm" readonly aria-label="' . rpos_t('sales_refund') . '">'); ?>
                </div>
            </div>
        <?php endforeach; ?>
        <input type="hidden" name="number_of_payments" value="<?php echo count($form['payments']); ?>">

        <?php foreach (['customer' => [$form['customer_name'], $sale['customer_id'] === null ? '' : (string) (int) $sale['customer_id'], 'sales_customer'],
                        'employee' => [$form['employee_name'], (string) (int) $sale['employee_id'], 'sales_employee']] as $who => [$name, $id, $label]) : ?>
            <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
                <div class="tw-col-8 rf-host rpos-suggest-host">
                    <input type="text" name="<?php echo $who; ?>_name" id="<?php echo $who; ?>_name" value="<?php echo rpos_e($sent($who . '_name', $name)); ?>" class="tw-input tw-input-sm" placeholder=" "
                           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?php echo $who; ?>_picks" autocomplete="off" spellcheck="false"
                           hx-get="<?php echo rpos_e(rpos_url('sales/pick_' . $who)); ?>" hx-trigger="input changed delay:300ms" hx-target="#<?php echo $who; ?>_picks" hx-swap="innerHTML" hx-sync="this:replace" hx-indicator="this"
                           hx-vals='js:{term: document.getElementById("<?php echo $who; ?>_name").value}' data-rpos-pick="<?php echo $who; ?>_id">
                    <label for="<?php echo $who; ?>_name" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t($label); ?></label>
                    <input type="hidden" name="<?php echo $who; ?>_id" id="<?php echo $who; ?>_id" value="<?php echo rpos_e($sent($who . '_id', $id)); ?>">
                    <div id="<?php echo $who; ?>_picks" class="rpos-suggest" data-for="<?php echo $who; ?>_name"></div>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if (!empty($form['buyer'])) : ?>
            <?php
            $buyer = $form['buyer'];
            $buyer_fields = [['id_number', $buyer['id_label'], \Radiance\Pos\DiscountBuyer::ID_MAX, 'text'], ['name', \Radiance\Lang::line('rpos_sales_buyer_name'), \Radiance\Pos\DiscountBuyer::NAME_MAX, 'text'],
                ['tin', 'TIN', \Radiance\Pos\DiscountBuyer::TIN_MAX, 'text']];
            if ((string) $buyer['code'] === 'SP') {
                $buyer_fields[] = ['child_name', \Radiance\Lang::line('rpos_sales_buyer_child'), \Radiance\Pos\DiscountBuyer::NAME_MAX, 'text'];
                $buyer_fields[] = ['child_birth_date', \Radiance\Lang::line('rpos_sales_buyer_child_birth'), 10, 'date'];
            }
            ?>
            <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf-caption" id="rpos-sale-buyer">
                <span class="tw-form-label tw-col-8 rf-caption-label"><?php echo rpos_e(\Radiance\Lang::line('rpos_sales_buyer_heading', (string) $buyer['code'])); ?></span>
            </div>
            <?php foreach ($buyer_fields as [$field, $label, $max, $type]) : ?>
                <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
                    <div class="tw-col-8 rf-host">
                        <input type="<?php echo $type; ?>" name="buyer_<?php echo $field; ?>" id="buyer_<?php echo $field; ?>" value="<?php echo rpos_e($sent('buyer_' . $field, (string) $buyer[$field])); ?>" class="tw-input tw-input-sm" placeholder=" "<?php echo $type === 'text' ? ' maxlength="' . (int) $max . '"' : ''; ?> autocomplete="off" spellcheck="false"<?php echo $field === 'id_number' || $field === 'name' ? ' required' : ''; ?>>
                        <label for="buyer_<?php echo $field; ?>" class="tw-form-label tw-col-3 rf-label<?php echo $field === 'id_number' || $field === 'name' ? ' required' : ''; ?>" style="--rf-left: 15px;"><?php echo rpos_e($label); ?></label>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm rf">
            <div class="tw-col-8 rf-host">
                <textarea name="comment" id="comment" cols="40" rows="10" class="tw-input tw-input-sm" placeholder=" "><?php echo rpos_e($sent('comment', (string) ($sale['comment'] ?? ''))); ?></textarea>
                <label for="comment" class="tw-form-label tw-col-3 rf-label" style="--rf-left: 15px;"><?php echo rpos_t('sales_comment'); ?></label>
            </div>
        </div>
    </fieldset>
</form>
</div>
