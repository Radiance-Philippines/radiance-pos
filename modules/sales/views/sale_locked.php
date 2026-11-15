<?php
/*
 * A completed or voided sale's dialog (#97; owner, 2026-10-25: "Void with reason" = no edits after completion; a
 * mistake is voided with a reason and its own void number, then rung again; every action logged). Read-only: the sale
 * as it was issued (receipt, the BIR machine's invoice number, date, customer, cashier, payments, the special-discount
 * buyer, the comment as rung), Receipt / Invoice / Share / Send Invoice, its notes (added to the activity log, never to
 * the sale), and, while it may be voided (completed, its Z not closed, the sales_delete grant), Void: why (the reasons,
 * the text required for "other"), done from the footer's red Void (ts/rpos-sales-manage.ts asks first). A voided
 * sale shows its void (number, when, who, why) and its VOID slip.
 */
use Radiance\Pos\Payment;
use Radiance\Pos\Schema;
use Radiance\Pos\Voids;

$sale = $form['sale'];
$sale_id = (int) $sale['sale_id'];
$action = rpos_url('sales/save/' . $sale_id);
$completed = (int) $sale['sale_status'] === \Radiance\Pos\SaveRows::COMPLETED;
$voided = (int) $sale['sale_status'] === \Radiance\Pos\SaveRows::CANCELED;
$void = $form['void'];
$at = static fn (?string $time): string => $time === null || $time === '' ? '' : date($date_format, strtotime($time) ?: 0);
$chosen = is_string($posted['void_reason'] ?? null) ? $posted['void_reason'] : '';
$typed = is_string($posted['void_text'] ?? null) ? $posted['void_text'] : '';
$type_label = match ((int) $sale['sale_type']) {
    \Radiance\Pos\SaveRows::SALE_TYPE_INVOICE => \Radiance\Lang::line('sales_invoice'),
    \Radiance\Pos\SaveRows::SALE_TYPE_RETURN => \Radiance\Lang::line('sales_return'),
    \Radiance\Pos\SaveRows::SALE_TYPE_WORK_ORDER => \Radiance\Lang::line('sales_work_order'),
    \Radiance\Pos\SaveRows::SALE_TYPE_QUOTE => \Radiance\Lang::line('sales_quote'),
    default => \Radiance\Lang::line('sales_receipt'),
};
$rows = [
    [rpos_t('sales_receipt_number'), '<a href="' . rpos_e(rpos_url('sales/receipt/' . $sale_id)) . '" target="_blank" rel="noopener">POS ' . $sale_id . '</a> · ' . rpos_e($type_label)],
];
if ($document !== null) {
    $rows[] = [rpos_e($document['label']), rpos_e($document['value'])];
}
$rows[] = [rpos_t('sales_date'), rpos_e($at((string) $sale['sale_time']))];
if ($form['customer_name'] !== '') {
    $rows[] = [rpos_t('sales_customer'), rpos_e($form['customer_name'])];
}
$rows[] = [rpos_t('rpos_sales_receipt_cashier'), rpos_e($form['employee_name'])];
if (!empty($sale['invoice_number'])) {
    $rows[] = [rpos_t('sales_invoice_number'), rpos_e((string) $sale['invoice_number'])];
}
if ($total !== '') {
    $rows[] = [rpos_t('rpos_void_total'), '<b>' . rpos_e($total) . '</b>'];
}
$paid = [];
foreach ($form['payments'] as $row) {
    $amount = $display->currency(Schema::num('sales_payments', 'payment_amount', $row['payment_amount']));
    $refund = Schema::num('sales_payments', 'cash_refund', $row['cash_refund']);
    $paid[] = rpos_e(explode(':', (string) $row['payment_type'])[0] . ' ' . $amount . ($refund->sign() !== 0 ? ' (' . \Radiance\Lang::line('sales_change_due') . ' ' . $display->currency($refund) . ')' : ''));
}
if ($paid !== []) {
    $rows[] = [rpos_t('sales_payment'), implode('<br>', $paid)];
}
if (!empty($form['buyer'])) {
    $b = $form['buyer'];
    $rows[] = [rpos_e(\Radiance\Lang::line('rpos_sales_buyer_heading', (string) $b['code'])), rpos_e($b['id_label'] . ': ' . $b['id_number']) . '<br>' . rpos_e((string) $b['name']) . ((string) $b['tin'] !== '' ? '<br>TIN: ' . rpos_e((string) $b['tin']) : '')];
}
if ((string) ($sale['comment'] ?? '') !== '') {
    $rows[] = [rpos_t('sales_comment'), nl2br(rpos_e((string) $sale['comment']))];
}
// #350: a return's original receipt and reason, each in its own row as the VOID slip prints a reason (one colon, never two)
if (!empty($form['return'])) {
    $r_mark = $form['return'];
    if ($r_mark['for'] !== null) {
        $rows[] = [rpos_t('rpos_return_receipt_label'), rpos_e($r_mark['for'])];
    }
    $rows[] = [rpos_t('rpos_return_reason_label'), rpos_e($r_mark['reason'])];
}
?>
<div id="sales_edit_wrap" data-rpos-dialog-default="close">
<ul id="error_message_box" class="error_message_box"<?php echo $errors === [] ? ' hidden' : ''; ?> role="alert">
    <?php foreach (array_unique($errors) as $message) : ?>
        <li><label class="has-error"><?php echo rpos_e($message); ?></label></li>
    <?php endforeach; ?>
</ul>

<form action="<?php echo rpos_e($action); ?>" id="sales_edit_form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
      hx-post="<?php echo rpos_e($action); ?>" hx-target="#sales_edit_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog"
      data-rpos-dialog-form data-rpos-sales-edit data-rpos-sale-locked data-rpos-can-void="<?php echo $can_void ? '1' : '0'; ?>"
      data-confirm-void="<?php echo rpos_t('rpos_void_confirm', 'POS ' . $sale_id); ?>" data-void-pick="<?php echo rpos_t('rpos_void_reason_required'); ?>">
    <?php echo rpos_csrf_field(); ?>
    <input type="hidden" name="rpos_action" value="close" data-rpos-action>

    <?php if ($voided) : ?>
        <div class="rpos-void-banner" role="note">
            <p class="rpos-void-banner-title">VOID<?php echo $void !== null && $void['number'] !== null ? ' · VOID No. ' . rpos_e(Bir_machines::number((int) $void['number'])) : ''; ?></p>
            <?php if ($void !== null) : ?>
                <p><?php echo rpos_t('rpos_void_voided_by', $at((string) $void['voided_at']), $void['voided_by_name'] !== '' ? $void['voided_by_name'] : '#' . $void['voided_by']); ?></p>
                <p><?php echo rpos_t('rpos_void_reason_label'); ?>: <?php echo $void['reason_code'] !== null
                    ? rpos_t('rpos_void_reason_' . $void['reason_code']) . ($void['reason_text'] !== '' ? ': ' . rpos_e($void['reason_text']) : '')
                    : rpos_t('rpos_void_reason_none'); ?></p>
            <?php else : ?>
                <p><?php echo rpos_t('rpos_void_reason_none'); ?></p>
            <?php endif; ?>
            <p class="rpos-void-banner-actions"><a class="tw-btn tw-btn-danger tw-btn-sm" href="<?php echo rpos_e(rpos_url('sales/void_slip/' . $sale_id)); ?>" target="_blank" rel="noopener" id="rpos-void-slip-link"><span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_void_slip_print'); ?></a></p>
            <p class="rpos-void-banner-note"><?php echo rpos_t('rpos_void_final'); ?></p>
        </div>
    <?php elseif ($completed) : ?>
        <p class="rpos-sale-locked-note"><span class="glyphicon glyphicon-lock" aria-hidden="true"></span> <?php echo rpos_t('rpos_void_locked_note'); ?></p>
    <?php endif; ?>

    <?php if ($form['closed_z'] !== null) : ?>
        <p class="tw-alert tw-alert-warning rpos-sale-after-z"><?php echo rpos_t('rpos_void_after_z', Bir_machines::number($form['closed_z']['number']), (string) $form['closed_z']['z_counter'], 'POS ' . $sale_id); ?></p>
    <?php endif; ?>

    <dl class="rpos-sale-view">
        <?php foreach ($rows as [$label, $value]) : ?>
            <div class="rpos-sale-view-row"><dt><?php echo $label; ?></dt><dd><?php echo $value; ?></dd></div>
        <?php endforeach; ?>
    </dl>

    <div class="rpos-sale-actions">
        <a class="tw-btn tw-btn-info tw-btn-sm" href="<?php echo rpos_e(rpos_url('sales/receipt/' . $sale_id)); ?>" target="_blank" rel="noopener" id="rpos-sale-receipt"><span class="glyphicon glyphicon-usd" aria-hidden="true"></span> <?php echo rpos_t('sales_show_receipt'); ?></a>
        <?php if (!empty($sale['invoice_number'])) : ?>
            <a class="tw-btn tw-btn-info tw-btn-sm" href="<?php echo rpos_e(rpos_url('sales/invoice/' . $sale_id)); ?>" target="_blank" rel="noopener" id="rpos-sale-invoice"><span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span> <?php echo rpos_t('sales_show_invoice'); ?></a>
        <?php endif; ?>
        <?php /* Share in chat (#62): the share form takes this dialog's place */ ?>
        <?php if (\Radiance\Features::on('chat')) { echo Table_list::dialog_link(rpos_url('chat/share') . '?ref=sale:' . $sale_id, \Radiance\Lang::line('rpos_chat_share'), '<span class="glyphicon glyphicon-share" aria-hidden="true"></span> ' . rpos_t('rpos_chat_share'), ['submit' => \Radiance\Lang::line('rpos_chat_share_send')], 'button', 'tw-btn tw-btn-info tw-btn-sm'); } /* only while the admin has the chat on (#326) */ ?>
        <?php if ($can_mail && !empty($sale['invoice_number']) && $form['customer_email'] !== '') : ?>
            <button type="button" class="tw-btn tw-btn-info tw-btn-sm" id="send_invoice" hx-post="<?php echo rpos_e(rpos_url('sales/send_pdf/' . $sale_id . '/invoice')); ?>" hx-swap="none"
                    hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('sales_invoice_confirm') . ' ' . $form['customer_email']); ?>"><span class="glyphicon glyphicon-envelope" aria-hidden="true"></span> <?php echo rpos_t('sales_send_invoice'); ?></button>
        <?php endif; ?>
    </div>

    <?php if ($can_void) : ?>
        <fieldset class="rpos-void-form" id="rpos-sale-void">
            <legend><?php echo rpos_t('rpos_void_heading'); ?></legend>
            <p class="rpos-void-help"><?php echo rpos_t('rpos_void_help'); ?></p>
            <div class="rpos-void-reasons" role="radiogroup" aria-labelledby="rpos-void-reasons-label">
                <span id="rpos-void-reasons-label" class="rpos-void-label"><?php echo rpos_t('rpos_void_reason_label'); ?> <span class="required" aria-hidden="true">*</span></span>
                <?php foreach (Voids::REASONS as $code) : ?>
                    <label class="rpos-void-reason"><input type="radio" name="void_reason" value="<?php echo rpos_e($code); ?>"<?php echo $chosen === $code ? ' checked' : ''; ?> required> <span><?php echo rpos_t('rpos_void_reason_' . $code); ?></span></label>
                <?php endforeach; ?>
            </div>
            <label for="void_text" class="rpos-void-label"><?php echo rpos_t('rpos_void_text_label'); ?></label>
            <input type="text" name="void_text" id="void_text" class="tw-input tw-input-sm" maxlength="<?php echo Voids::TEXT_MAX; ?>" value="<?php echo rpos_e($typed); ?>" autocomplete="off" aria-describedby="void_text_help">
            <p class="rpos-void-help" id="void_text_help"><?php echo rpos_t('rpos_void_text_help'); ?></p>
        </fieldset>
    <?php elseif ($completed && !$may_void) : ?>
        <p class="rpos-void-help"><?php echo rpos_t('rpos_void_grant'); ?></p>
    <?php endif; ?>
</form>

<?php require __DIR__ . '/sale_notes.php'; ?>
</div>
