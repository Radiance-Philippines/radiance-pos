<?php
/*
 * Settings > Invoice (RadOSPOS views/configs/invoice_config.php). Unticking "Enable Invoicing" disables the invoice
 * fields and unticks work orders; as on OSPOS they are enabled again just before saving, so their values are kept, and
 * the invoice type and line sequence (which OSPOS left disabled and so saved empty) keep theirs.
 */
use RposConfig\Form;
use RposConfig\Options;

$rpos_number = static fn (string $name): string => Form::text_row('config_' . $name, $name, $v($name), 'tw-col-2', false, ['type' => 'number', 'class' => 'tw-input tw-input-sm required']);

echo Form::open('save_invoice', 'invoice_config_form');
?>
    <div id="config_wrapper">
        <fieldset id="config_info">
            <?php echo Form::head('invoice'); ?>

            <?php echo Form::checkbox_row('config_invoice_enable', 'invoice_enable', $v('invoice_enable') === '1'); ?>
            <?php echo Form::select_row('config_invoice_type', 'invoice_type', Options::invoice_types(), $v('invoice_type'), 'tw-col-3'); ?>
            <?php echo Form::text_row('config_recv_invoice_format', 'recv_invoice_format', $v('recv_invoice_format')); ?>
            <?php echo Form::textarea_row('config_invoice_default_comments', 'invoice_default_comments', $v('invoice_default_comments'), 'tw-col-5'); ?>
            <?php echo Form::textarea_row('config_invoice_email_message', 'invoice_email_message', $v('invoice_email_message'), 'tw-col-5'); ?>
            <?php echo Form::select_row('config_line_sequence', 'line_sequence', Options::line_sequences(), $v('line_sequence')); ?>
            <?php echo Form::text_row('config_sales_invoice_format', 'sales_invoice_format', $v('sales_invoice_format')); ?>
            <?php echo $rpos_number('last_used_invoice_number'); ?>
            <?php echo Form::text_row('config_sales_quote_format', 'sales_quote_format', $v('sales_quote_format')); ?>
            <?php echo $rpos_number('last_used_quote_number'); ?>
            <?php echo Form::textarea_row('config_quote_default_comments', 'quote_default_comments', $v('quote_default_comments'), 'tw-col-5'); ?>
            <?php echo Form::checkbox_row('config_work_order_enable', 'work_order_enable', $v('work_order_enable') === '1'); ?>
            <?php echo Form::text_row('config_work_order_format', 'work_order_format', $v('work_order_format')); ?>
            <?php echo $rpos_number('last_used_work_order_number'); ?>

            <?php echo Form::submit('submit_invoice'); ?>
        </fieldset>
    </div>
</form>
