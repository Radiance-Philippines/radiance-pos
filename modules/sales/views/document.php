<?php
/*
 * The invoice, tax invoice, quote and work order pages (RadOSPOS views/sales/invoice.php, tax_invoice.php,
 * quote.php, work_order.php; css/invoice.css): Print, Send (the customer has an email and the shop sends mail), back
 * to the register, Daily Sales (invoices) or Discard (a quote / work order just saved), then the printed page.
 */
$r = $receipt;
$kind = $r['kind'];
$btn = 'tw-btn tw-btn-info tw-btn-sm touch:tw-py-[11px] phone:tw-block phone:tw-w-full phone:tw-px-1.5';
$is_invoice = $kind === 'invoice' || $kind === 'tax_invoice';
$send_type = $is_invoice ? 'invoice' : $kind;
$send_label = ['invoice' => 'sales_send_invoice', 'quote' => 'sales_send_quote', 'work_order' => 'sales_send_work_order'][$send_type];
$discard = !$is_invoice && $r['animate'];
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sales.css'); ?>">

<div class="rpos-receipt-page rpos-document-page" id="rpos-receipt-page" data-print-after-sale="<?php echo $r['print_after_sale'] ? '1' : '0'; ?>"
     data-autoreturn="<?php echo (int) \Radiance\AppConfig::get('print_delay_autoreturn', '0'); ?>" data-sales-url="<?php echo rpos_e(rpos_url('sales')); ?>">
    <div class="print_hide phone:tw-mx-2 phone:tw-mb-3 phone:tw-flex phone:tw-flex-wrap phone:tw-gap-2 phone:[&>a]:tw-flex-[1_1_30%] phone:[&>button]:tw-flex-[1_1_30%] phone:[&>form]:tw-flex-[1_1_30%]" id="control_buttons" style="text-align:right">
        <a href="#" data-print><div class="<?php echo $btn; ?>" id="show_print_button"><span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?></div></a>
        <?php \Radiance\Lang::load('rpos_chat'); /* Share in chat (#62) */ ?>
        <?php echo Table_list::dialog_link(rpos_url('chat/share') . '?ref=sale:' . (int) $r['sale_id'], \Radiance\Lang::line('rpos_chat_share'), '<span class="glyphicon glyphicon-share">&nbsp;</span>' . rpos_t('rpos_chat_share'), ['submit' => \Radiance\Lang::line('rpos_chat_share_send')], 'button', $btn); ?>
        <?php if ($r['can_send']) : ?>
            <button type="button" class="<?php echo $btn; ?>" id="show_email_button" hx-post="<?php echo rpos_e(rpos_url('sales/send_pdf/' . (int) $r['sale_id'] . '/' . $send_type)); ?>" hx-swap="none"<?php echo $r['auto_email'] ? ' hx-trigger="click, load"' : ''; ?>>
                <span class="glyphicon glyphicon-envelope">&nbsp;</span><?php echo rpos_t($send_label); ?>
            </button>
        <?php endif; ?>
        <?php /* the customer email as it would go, in a new tab, sent to no one (#79) */ ?>
        <a href="<?php echo rpos_e(rpos_url('sales/email_preview/' . (int) $r['sale_id'] . '/' . $send_type)); ?>" target="_blank" rel="noopener" class="<?php echo $btn; ?>" id="show_email_preview"><span class="glyphicon glyphicon-eye-open">&nbsp;</span><?php echo rpos_t('rpos_sales_email_preview_button'); ?></a>
        <a href="<?php echo rpos_url('sales'); ?>" class="<?php echo $btn; ?>" id="show_sales_button"><span class="glyphicon glyphicon-shopping-cart">&nbsp;</span><?php echo rpos_t('sales_register'); ?></a>
        <?php if ($is_invoice) : ?>
            <a href="<?php echo rpos_url('sales/manage'); ?>" class="<?php echo $btn; ?>" id="show_takings_button"><span class="glyphicon glyphicon-list-alt">&nbsp;</span><?php echo rpos_t('sales_takings'); ?></a>
        <?php elseif ($discard) : ?>
            <form method="post" action="<?php echo rpos_url('sales/discard_suspended_sale'); ?>" class="tw-inline-block tw-m-0">
                <?php echo rpos_csrf_field(); ?>
                <button type="submit" class="tw-btn tw-btn-danger tw-btn-sm touch:tw-py-[11px] phone:tw-block phone:tw-w-full phone:tw-px-1.5" id="discard_<?php echo $kind; ?>_button">
                    <span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t('sales_discard'); ?>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php require __DIR__ . '/void_mark.php'; /* a voided sale says VOID (#97) */ ?>
    <?php require __DIR__ . '/document_page.php'; ?>
</div>

<?php echo $dialog_html ?? ''; ?>

<script src="<?php echo rpos_asset('js/rpos-sales.js'); ?>" defer></script>
