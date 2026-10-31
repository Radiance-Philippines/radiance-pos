<?php
/*
 * One order to a supplier (#77): what can be done with it (Print, Preview email, Email supplier, Receive, Change while
 * open, Cancel), plainly why it cannot be emailed when it cannot (no address, email not set up), what happened to it
 * (made, emailed, received, cancelled, by whom), then the order itself as it prints: the shop, the number and date,
 * the supplier and where to deliver, each line with what came and what is still to come, the cost and total (with
 * receivings_change_price), the note. A line started from Low stock says why its quantity (not printed).
 * Controls are print_hide; public/js/rpos-orders.js prints.
 */
use Radiance\Lang;

$o = $order;
$button = 'tw-btn tw-btn-sm';
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-orders.css'); ?>">
<script src="<?php echo rpos_asset('js/rpos-orders.js'); ?>" defer></script>

<div class="rpos-orders rpos-order-page" data-order-id="<?php echo (int) $o['order_id']; ?>">
    <div class="print_hide rpos-order-toolbar">
        <a href="<?php echo rpos_e(rpos_url('orders')); ?>" class="<?php echo $button; ?> tw-btn-default rpos-order-back"><span class="glyphicon glyphicon-chevron-left"></span> <?php echo rpos_t('rpos_orders_title'); ?></a>
        <div class="rpos-order-buttons">
            <button type="button" class="<?php echo $button; ?> tw-btn-default" data-print><span class="glyphicon glyphicon-print">&nbsp;</span><?php echo rpos_t('common_print'); ?></button>
            <?php if ($can_email) : ?>
                <a href="<?php echo rpos_e(rpos_url('orders/email_preview/' . (int) $o['order_id'])); ?>" target="_blank" rel="noopener" class="<?php echo $button; ?> tw-btn-default" id="rpos-order-preview"><span class="glyphicon glyphicon-eye-open">&nbsp;</span><?php echo rpos_t('rpos_orders_preview_email'); ?></a>
                <button type="button" class="<?php echo $button; ?> tw-btn-info" id="rpos-order-email"<?php echo $email_ok && $mail_ready ? '' : ' disabled'; ?>
                        hx-post="<?php echo rpos_url('orders/email/' . (int) $o['order_id']); ?>" hx-swap="none" hx-disabled-elt="this"
                        hx-confirm="<?php echo rpos_e(Lang::line($o['sent_at'] !== null ? 'rpos_orders_confirm_email_again' : 'rpos_orders_confirm_email', $number, $supplier_email)); ?>"><span class="glyphicon glyphicon-envelope">&nbsp;</span><?php echo rpos_t($o['sent_at'] !== null ? 'rpos_orders_email_again' : 'rpos_orders_email'); ?></button>
            <?php endif; ?>
            <?php if ($can_receive) : ?>
                <button type="button" class="<?php echo $button; ?> tw-btn-success" id="rpos-order-receive" hx-post="<?php echo rpos_url('receivings/from_order/' . (int) $o['order_id']); ?>" hx-swap="none" hx-disabled-elt="this"
                        <?php echo $replaces ? 'hx-confirm="' . rpos_t('rpos_orders_confirm_replace') . '"' : ''; ?>><span class="glyphicon glyphicon-save">&nbsp;</span><?php echo rpos_t($status === 'partial' ? 'rpos_orders_receive_rest' : 'rpos_orders_receive'); ?></button>
            <?php endif; ?>
            <?php if ($can_edit) : ?>
                <button type="button" class="<?php echo $button; ?> tw-btn-default" id="rpos-order-edit" hx-post="<?php echo rpos_url('receivings/edit_order/' . (int) $o['order_id']); ?>" hx-swap="none" hx-disabled-elt="this"
                        <?php echo $replaces ? 'hx-confirm="' . rpos_t('rpos_orders_confirm_replace') . '"' : ''; ?>><span class="glyphicon glyphicon-pencil">&nbsp;</span><?php echo rpos_t('rpos_orders_change'); ?></button>
            <?php endif; ?>
            <?php if ($can_cancel) : ?>
                <button type="button" class="<?php echo $button; ?> tw-btn-danger" id="rpos-order-cancel" hx-post="<?php echo rpos_url('orders/cancel/' . (int) $o['order_id']); ?>" hx-swap="none" hx-disabled-elt="this"
                        hx-confirm="<?php echo rpos_e(Lang::line($status === 'partial' ? 'rpos_orders_confirm_cancel_rest' : 'rpos_orders_confirm_cancel', $number)); ?>"><span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t($status === 'partial' ? 'rpos_orders_cancel_rest' : 'rpos_orders_cancel'); ?></button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash !== null) : ?>
        <div class="tw-alert tw-alert-<?php echo rpos_e($flash[0]); ?> rpos-orders-flash print_hide" role="status"><?php echo rpos_e($flash[1]); ?>
            <?php if ($can_receive && $flash[0] === 'success') : /* the next step (#159): when it comes, receive it */ ?>
            <button type="button" class="tw-btn tw-btn-success tw-btn-sm rpos-orders-flash-next" hx-post="<?php echo rpos_url('receivings/from_order/' . (int) $o['order_id']); ?>" hx-swap="none" hx-disabled-elt="this"
                    <?php echo $replaces ? 'hx-confirm="' . rpos_t('rpos_orders_confirm_replace') . '"' : ''; ?>><?php echo rpos_icon('package-check'); ?><?php echo rpos_t('rpos_orders_next_receive'); ?></button>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($can_email && !$email_ok) : ?>
        <div class="tw-alert tw-alert-warning print_hide rpos-order-note" role="status">
            <?php echo rpos_e(Lang::line('rpos_orders_email_no_address', $supplier)); ?>
            <?php if ($can_suppliers) : ?>
                <?php echo Table_list::dialog_link(rpos_url('suppliers/view/' . (int) $o['supplier_id']), Lang::line('suppliers_update'), rpos_t('rpos_orders_add_email'), ['submit' => Lang::line('common_submit')], 'a', 'modal-dlg rpos-order-note-link'); ?>
            <?php endif; ?>
        </div>
    <?php elseif ($can_email && !$mail_ready) : ?>
        <div class="tw-alert tw-alert-warning print_hide rpos-order-note" role="status">
            <?php echo rpos_t('rpos_orders_email_not_set_up'); ?>
            <?php if ($can_config) : ?><a class="rpos-order-note-link" href="<?php echo rpos_e(rpos_url('config')); ?>"><?php echo rpos_t('rpos_orders_open_settings'); ?></a><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php // what happened to it ?>
    <ol class="rpos-order-history print_hide" aria-label="<?php echo rpos_t('rpos_orders_history'); ?>">
        <li><span class="rpos-order-dot"></span><?php echo rpos_e(Lang::line('rpos_orders_made', $when((string) $o['created_at']), $who((int) $o['employee_id']))); ?>
            <?php if ((string) $o['source'] === 'low_stock') : ?><span class="rpos-order-tag"><?php echo rpos_t('rpos_orders_from_low_stock'); ?></span><?php endif; ?></li>
        <?php if ($o['sent_at'] !== null) : ?>
            <li><span class="rpos-order-dot rpos-order-dot-sent"></span><?php echo rpos_e(Lang::line((int) $o['sent_count'] > 1 ? 'rpos_orders_emailed_times' : 'rpos_orders_emailed_once', $when((string) $o['sent_at']), (string) $o['sent_to'], $who((int) $o['sent_by']), (string) (int) $o['sent_count'])); ?></li>
        <?php endif; ?>
        <?php foreach ($receivings as $r) : ?>
            <li><span class="rpos-order-dot rpos-order-dot-received"></span><?php echo rpos_e(Lang::line('rpos_orders_received_in', $when($r['receiving_time']))); ?>
                <a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . $r['receiving_id'])); ?>">RECV <?php echo (int) $r['receiving_id']; ?></a></li>
        <?php endforeach; ?>
        <?php if ($o['received_at'] !== null && $status === 'received') : ?>
            <li><span class="rpos-order-dot rpos-order-dot-received"></span><?php echo rpos_e(Lang::line('rpos_orders_all_received', $when((string) $o['received_at']))); ?></li>
        <?php endif; ?>
        <?php if ($o['cancelled_at'] !== null) : ?>
            <li><span class="rpos-order-dot rpos-order-dot-cancelled"></span><?php echo rpos_e(Lang::line('rpos_orders_cancelled_by', $when((string) $o['cancelled_at']), $who((int) $o['cancelled_by']))); ?></li>
        <?php endif; ?>
    </ol>

    <article class="rpos-po" aria-labelledby="rpos-po-number">
        <header class="rpos-po-head">
            <div class="rpos-po-shop">
                <?php if ((string) $shop['logo'] !== '') : ?>
                    <img class="rpos-po-logo" src="<?php echo rpos_e(rpos_url('uploads/' . rawurlencode((string) $shop['logo']))); ?>" alt="<?php echo rpos_e((string) $shop['company']); ?>">
                <?php endif; ?>
                <div class="rpos-po-company"><?php echo rpos_e((string) $shop['company']); ?></div>
                <div class="rpos-po-muted"><?php echo nl2br(rpos_e((string) $shop['address'])); ?></div>
                <?php if ((string) $shop['phone'] !== '') : ?><div class="rpos-po-muted"><?php echo rpos_e((string) $shop['phone']); ?></div><?php endif; ?>
            </div>
            <div class="rpos-po-title">
                <div class="rpos-po-kicker"><?php echo rpos_t('rpos_orders_email_title'); ?></div>
                <div class="rpos-po-number" id="rpos-po-number"><?php echo rpos_e($number); ?></div>
                <div class="rpos-po-muted"><?php echo rpos_e($when((string) $o['created_at'])); ?></div>
                <div><?php echo Orders::badge($status); ?></div>
            </div>
        </header>

        <div class="rpos-po-parties">
            <div>
                <div class="rpos-po-label"><?php echo rpos_t('suppliers_supplier'); ?></div>
                <div class="rpos-po-strong"><?php echo rpos_e($supplier); ?></div>
                <?php if ($supplier_contact !== '' && $supplier_contact !== $supplier) : ?><div><?php echo rpos_e($supplier_contact); ?></div><?php endif; ?>
                <?php if ($supplier_email !== '') : ?><div><?php echo rpos_e($supplier_email); ?></div><?php endif; ?>
                <?php if ((string) $o['supplier_phone'] !== '') : ?><div><?php echo rpos_e((string) $o['supplier_phone']); ?></div><?php endif; ?>
                <?php if ((string) $o['supplier_address'] !== '') : ?><div class="rpos-po-muted"><?php echo rpos_e(trim($o['supplier_address'] . ' ' . $o['supplier_zip'] . ' ' . $o['supplier_city'])); ?></div><?php endif; ?>
            </div>
            <div>
                <div class="rpos-po-label"><?php echo rpos_t('rpos_orders_deliver_to'); ?></div>
                <div class="rpos-po-strong"><?php echo rpos_e((string) $shop['company']); ?></div>
                <?php if ($show_location) : ?><div><?php echo rpos_e((string) $o['location_name']); ?></div><?php endif; ?>
                <div class="rpos-po-muted"><?php echo nl2br(rpos_e((string) $shop['address'])); ?></div>
            </div>
        </div>

        <div class="rpos-po-scroll">
        <table class="rpos-po-lines">
            <thead>
                <tr>
                    <th class="rpos-po-n">#</th>
                    <th><?php echo rpos_t('items_item'); ?></th>
                    <th class="rpos-po-num"><?php echo rpos_t('rpos_orders_ordered'); ?></th>
                    <?php if ($any_received) : ?>
                        <th class="rpos-po-num"><?php echo rpos_t('rpos_orders_received'); ?></th>
                        <th class="rpos-po-num"><?php echo rpos_t('rpos_orders_to_come'); ?></th>
                    <?php endif; ?>
                    <?php if ($show_prices) : ?>
                        <th class="rpos-po-num"><?php echo rpos_t('receivings_cost'); ?></th>
                        <th class="rpos-po-num"><?php echo rpos_t('rpos_orders_line_total'); ?></th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lines as $line) : ?>
                    <tr<?php echo $line['done'] && $any_received ? ' class="rpos-po-done"' : ''; ?>>
                        <td class="rpos-po-n"><?php echo (int) $line['line']; ?></td>
                        <td>
                            <div class="rpos-po-item"><?php echo rpos_e($line['name']); ?><?php if ($line['deleted']) : ?> <span class="rpos-order-tag"><?php echo rpos_t('rpos_orders_item_deleted'); ?></span><?php endif; ?></div>
                            <?php if ($line['number'] !== '') : ?><div class="rpos-po-muted"><?php echo rpos_e($line['number']); ?></div><?php endif; ?>
                            <?php if ($line['reason'] !== '') : ?><div class="rpos-po-why print_hide"><?php echo rpos_e($line['reason']); ?></div><?php endif; ?>
                        </td>
                        <td class="rpos-po-num" data-label="<?php echo rpos_t('rpos_orders_ordered'); ?>"><?php echo rpos_e($line['quantity']); ?></td>
                        <?php if ($any_received) : ?>
                            <td class="rpos-po-num" data-label="<?php echo rpos_t('rpos_orders_received'); ?>"><?php echo rpos_e($line['received']); ?></td>
                            <td class="rpos-po-num" data-label="<?php echo rpos_t('rpos_orders_to_come'); ?>"><?php echo rpos_e($line['left']); ?></td>
                        <?php endif; ?>
                        <?php if ($show_prices) : ?>
                            <td class="rpos-po-num" data-label="<?php echo rpos_t('receivings_cost'); ?>"><?php echo rpos_e($line['cost']); ?></td>
                            <td class="rpos-po-num rpos-po-strong" data-label="<?php echo rpos_t('rpos_orders_line_total'); ?>"><?php echo rpos_e($line['total']); ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <?php if ($show_prices) : ?>
                <tfoot>
                    <tr>
                        <td colspan="<?php echo 3 + ($any_received ? 2 : 0) + 1; ?>" class="rpos-po-num"><?php echo rpos_t('rpos_orders_total'); ?></td>
                        <td class="rpos-po-num rpos-po-total"><?php echo rpos_e($total); ?></td>
                    </tr>
                </tfoot>
            <?php endif; ?>
        </table>
        </div>

        <?php if (trim((string) $o['comment']) !== '') : ?>
            <div class="rpos-po-note"><div class="rpos-po-label"><?php echo rpos_t('rpos_orders_note'); ?></div><?php echo nl2br(rpos_e((string) $o['comment'])); ?></div>
        <?php endif; ?>
    </article>
</div>

<?php echo $dialog_html; ?>
