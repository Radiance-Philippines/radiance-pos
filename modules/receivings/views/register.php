<?php
/*
 * The receiving screen: the mode and the stock
 * source / destination, the item box, the lines, then the supplier, the total and the finish form. Redrawn by HTMX
 * after every action into #rpos-register (views/register_page.php). Desktop: lines 70% / supplier and total 29%, the
 * lines a table. Below 992 px each line is a card, as the cashier's register draws it (owner, 2026-11-01: "panget na
 * mobile view", #206). The order of a card: the name and stock, with Delete on the right; the item no.; Cost and SRP;
 * Qty and Pieces per pack; then the Total. The mode bar's buttons share one even grid, and Add item sits beside the
 * box. A tablet has 60% / 39%; a phone stacks everything (public/css/rpos-receivings.css).
 *
 * Cost (Wholesale) and SRP (Retail) columns show with receivings_change_price; they can be typed with the items module
 * too, outside a requisition (C-017). There is no discount box (C-018). The line total is the engine's (C-020: never
 * SRP x whole packs x whole quantity).
 *
 * Order mode (an order to the supplier, modules/orders, #77): the same screen without SRP, serials, payment and
 * receipt; each line and the total at cost (shown only with receivings_change_price, as the Cost column), with what
 * is already on order; the supplier is needed; Save order keeps it as an order and changes no stock, cost or SRP.
 * Orders and Start from low stock are on the mode bar. A screen filled from an order says which, with Let go.
 */
$cart_input = 'tw-input tw-input-sm';

$cart_count = count($lines);
$requisition = $mode === 'requisition';
// phone keypad for number boxes; return mode keeps the full keyboard for the minus sign (no minus on the iOS pad)
$quantity_inputmode = $mode === 'return' ? 'text' : 'decimal';
$tabindex = 0;
?>
<div id="rpos-register-messages">
    <?php if ($order_link !== null) : ?>
        <div class="tw-alert tw-alert-info rpos-recv-order-link" role="status">
            <span><?php echo rpos_e(\Radiance\Lang::line($order_mode ? 'rpos_orders_filling_edit' : 'rpos_orders_filling_receive', $order_link['number'], $order_link['supplier'])); ?></span>
            <a href="<?php echo rpos_e(rpos_url('orders/show/' . $order_link['id'])); ?>" class="rpos-recv-order-open"><?php echo rpos_t('rpos_orders_open_order'); ?></a>
            <button type="button" class="tw-btn tw-btn-default tw-btn-xs" hx-post="<?php echo rpos_url('receivings/unlink_order'); ?>"><?php echo rpos_icon('unlink'); ?><?php echo rpos_t('rpos_orders_let_go'); ?></button>
        </div>
    <?php endif; ?>
    <?php foreach ($messages as [$kind, $text]) : ?>
        <?php if ($text !== '') : ?>
            <div class="tw-alert tw-alert-dismissible tw-alert-<?php echo $kind; ?>" role="<?php echo $kind === 'danger' ? 'alert' : 'status'; ?>"><?php echo rpos_e($text); ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>

<div id="register_wrapper" class="phone:tw-mx-2 phone:tw-w-auto phone:tw-float-none">

    <?php // Top register controls ?>
    <form id="mode_form" class="tw-card" hx-post="<?php echo rpos_url('receivings/change_mode'); ?>" hx-trigger="change">
        <div class="tw-card-body form-group tw-m-0 tw-p-[.7em]">
            <ul class="rpos-recv-modebar">
                <?php // each caption with its box (a phone and a tablet put the caption above it, #206) ?>
                <li class="tw-float-left first_li rpos-recv-field">
                    <label for="rpos-mode" class="tw-form-label"><?php echo rpos_t('receivings_mode'); ?></label>
                    <?php echo \Radiance\Picker::select('mode', (string) $mode, $modes, ['id' => 'rpos-mode']); ?>
                </li>

                <?php if ($show_locations) : ?>
                    <li class="tw-float-left rpos-recv-field">
                        <label for="rpos-stock-source" class="tw-form-label"><?php echo rpos_t('receivings_stock_source'); ?></label>
                        <?php echo \Radiance\Picker::select('stock_source', (string) $source, $locations, ['id' => 'rpos-stock-source']); ?>
                    </li>

                    <?php if ($requisition) : ?>
                        <li class="tw-float-left rpos-recv-field">
                            <label for="rpos-stock-destination" class="tw-form-label"><?php echo rpos_t('receivings_stock_destination'); ?></label>
                            <?php echo \Radiance\Picker::select('stock_destination', (string) $destination, $locations, ['id' => 'rpos-stock-destination']); ?>
                        </li>
                    <?php endif; ?>
                <?php endif; ?>
                <?php // orders to suppliers (#77, #78): the list and the smart order, beside the mode ?>
                <li class="tw-float-right rpos-recv-order-links">
                    <?php // Upload DR (#196) and the DRs waiting for approval (#195): modules/receiving_drafts answers its own
                    // buttons, put in this button's place (outerHTML), so every button here is one of the same grid (#206) ?>
                    <a href="<?php echo rpos_e(rpos_url('receiving_drafts/upload')); ?>" class="tw-btn tw-btn-primary tw-btn-sm" id="rpos-upload-dr" hx-get="<?php echo rpos_e(rpos_url('receiving_drafts/badge')); ?>" hx-trigger="load" hx-target="this" hx-swap="outerHTML"><?php \Radiance\Lang::load('rpos_drafts'); echo rpos_icon('camera') . rpos_t('rpos_drafts_upload'); ?></a>
                    <a href="<?php echo rpos_e(rpos_url('orders/low_stock')); ?>" class="tw-btn tw-btn-default tw-btn-sm" id="rpos-low-stock-order"><span class="glyphicon glyphicon-stats">&nbsp;</span><?php echo rpos_t('rpos_orders_start_low_stock'); ?></a>
                    <a href="<?php echo rpos_e(rpos_url('orders')); ?>" class="tw-btn tw-btn-default tw-btn-sm" id="rpos-orders-list"><span class="glyphicon glyphicon-list-alt">&nbsp;</span><?php echo rpos_t('rpos_orders_title'); ?></a>
                    <?php if (!empty($can_papers)) : ?>
                        <a href="<?php echo rpos_e(rpos_url('supplier_papers')); ?>" class="tw-btn tw-btn-default tw-btn-sm" id="rpos-supplier-papers"><span class="glyphicon glyphicon-file">&nbsp;</span><?php echo rpos_e(\Radiance\Lang::line('rpos_papers_open')); ?></a>
                    <?php endif; ?>
                </li>
            </ul>
        </div>
    </form>

    <form id="add_item_form" class="tw-card" hx-post="<?php echo rpos_url('receivings/add'); ?>" autocomplete="off">
        <div class="tw-card-body form-group tw-m-0 tw-p-[.7em]">
            <ul class="rpos-recv-itembar">
                <li class="tw-float-left first_li rpos-recv-item-label">
                    <label for="item" class="tw-form-label"><?php echo rpos_t($mode === 'return' ? 'receivings_find_or_scan_item_or_receipt' : 'receivings_find_or_scan_item'); ?></label>
                </li>
                <li class="rpos-suggest-host tw-float-left rpos-recv-item-box">
                    <?php // no placeholder; the hint is written into the box when it is left (public/js/rpos-receivings.js) ?>
                    <input type="text" name="item" id="item" value="" size="50" tabindex="<?php echo ++$tabindex; ?>" class="tw-input tw-input-sm"
                           data-rpos-hint="<?php echo rpos_t('sales_start_typing_item_name'); ?>"
                           autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go"
                           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="item_suggestions"
                           hx-get="<?php echo rpos_url('receivings/stock_item_search'); ?>" hx-trigger="keyup changed delay:300ms" hx-target="#item_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                    <div id="item_suggestions" class="rpos-suggest" role="listbox" data-for="item"></div>
                </li>
                <li class="tw-float-right rpos-recv-new-item">
                    <?php // the items module's form in the slide-over; saved, the item goes into the receiving (public/js/rpos-receivings.js) ?>
                    <?php echo str_replace('<button type="button"', '<button type="button" id="new_item_button"', Table_list::dialog_link(
                        rpos_url('items/view'),
                        \Radiance\Lang::line('sales_new_item'),
                        '<span class="glyphicon glyphicon-tag">&nbsp;</span>' . rpos_t('sales_new_item'),
                        ['submit' => \Radiance\Lang::line('common_submit'), 'new' => \Radiance\Lang::line('common_new')],
                        'button',
                        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg'
                    )); ?>
                </li>
            </ul>
        </div>
    </form>

    <?php // Receiving Items List; below 992 px one card per line, newest first (#206); a cell's caption shows only on a card ?>
    <?php $cell_label = static fn (string $key): string => '<span class="rpos-recv-cell-label">' . rpos_t($key) . '</span>'; ?>
    <div class="rpos-recv-lines">
    <table class="sales_table_100" id="register">
        <thead>
            <tr>
                <th style="width:5%;"><?php echo rpos_t('common_delete'); ?></th>
                <th style="width:15%;"><?php echo rpos_t('sales_item_number'); ?></th>
                <th style="width:23%;"><?php echo rpos_t('receivings_item_name'); ?></th>
                <?php if ($show_prices) : ?>
                    <th style="width:10%;"><?php echo rpos_t('receivings_cost'); ?></th>
                    <?php if (!$order_mode) : ?>
                        <th style="width:10%;"><?php echo rpos_t('receivings_srp'); ?></th>
                    <?php endif; ?>
                <?php endif; ?>
                <th style="width:13%;"><?php echo rpos_t('receivings_quantity'); ?></th>
                <th style="width:10%;"><?php echo rpos_t('receivings_ship_pack'); ?></th>
                <th style="width:10%;"><?php echo rpos_t('receivings_total'); ?></th>
            </tr>
        </thead>

        <?php if ($cart_count === 0) : ?>
            <tbody id="cart_contents">
                <tr>
                    <td colspan="8">
                        <div class="tw-alert tw-alert-info"><?php echo rpos_t('receivings_no_items_yet'); ?></div>
                    </td>
                </tr>
            </tbody>
        <?php else : ?>
            <?php // each line is its own <tbody>, one HTMX form ?>
            <?php foreach (array_reverse($lines) as $item) : ?>
                <?php
                $line_no = $item['line'];
                $edit_url = rpos_url('receivings/edit_item/' . $line_no);
                ?>
                <tbody class="cart-line-group" id="cart_<?php echo $line_no; ?>" data-line="<?php echo $line_no; ?>"
                       hx-post="<?php echo $edit_url; ?>" hx-trigger="change, keydown[key=='Enter'&&target.tagName=='INPUT']" hx-include="this" hx-sync="this:queue last">
                    <tr class="cart-line">
                        <td class="cart-del">
                            <button type="button" class="delete_item_button rpos-icon-btn"
                                    hx-post="<?php echo rpos_url('receivings/delete_item/' . $line_no); ?>" hx-sync="this:drop" title="<?php echo rpos_t('common_delete'); ?>" aria-label="<?php echo rpos_t('common_delete'); ?>">
                                <span class="glyphicon glyphicon-trash"></span>
                            </button>
                        </td>
                        <td class="cart-num"><?php echo $cell_label('sales_item_number'); ?><?php echo rpos_e($item['number']); ?></td>
                        <td class="cart-name" style="text-align:center;">
                            <span class="cart-name-text"><?php echo rpos_e($item['name']); ?></span><br /> <span class="cart-stock"><?php echo rpos_e($item['in_stock']); ?></span>
                            <?php if ($item['on_order'] !== '') : ?><br /><span class="rpos-recv-on-order"><?php echo rpos_e($item['on_order']); ?></span><?php endif; ?>
                        </td>

                        <?php if ($show_prices) : ?>
                            <?php if ($can_change_price) : ?>
                                <td class="cart-cost"><?php echo $cell_label('receivings_cost'); ?><input type="text" name="cost" autocomplete="off" value="<?php echo rpos_e($item['cost_input']); ?>" class="<?php echo $cart_input; ?>" inputmode="decimal" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();" aria-label="<?php echo rpos_t('receivings_cost'); ?>"></td>
                                <?php if (!$order_mode) : ?>
                                    <td class="cart-srp"><?php echo $cell_label('receivings_srp'); ?><input type="text" name="srp" autocomplete="off" value="<?php echo rpos_e($item['srp_input']); ?>" class="<?php echo $cart_input; ?>" inputmode="decimal" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();" aria-label="<?php echo rpos_t('receivings_srp'); ?>"></td>
                                <?php endif; ?>
                            <?php else : ?>
                                <td class="cart-cost"><?php echo $cell_label('receivings_cost'); ?><?php echo rpos_e($display->currency($item['cost'])); ?></td>
                                <?php if (!$order_mode) : ?>
                                    <td class="cart-srp"><?php echo $cell_label('receivings_srp'); ?><?php echo rpos_e($display->currency($item['srp'])); ?></td>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>

                        <td class="cart-qty">
                            <?php echo $cell_label('receivings_quantity'); ?>
                            <?php // − and + beside it (owner, 2026-10-24: "qty add + and - buttons????"; public/js/rpos.js), out of the Tab path ?>
                            <div class="rpos-stepper">
                                <button type="button" class="rpos-stepper-btn" data-rpos-step="-1" tabindex="-1" aria-label="<?php echo rpos_t('rpos_receivings_qty_less'); ?>">&minus;</button>
                                <input type="text" name="quantity" value="<?php echo rpos_e($item['quantity_input']); ?>" class="<?php echo $cart_input; ?>" inputmode="<?php echo $quantity_inputmode; ?>" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();" aria-label="<?php echo rpos_t('receivings_quantity'); ?>" autocomplete="off" data-rpos-stepper>
                                <button type="button" class="rpos-stepper-btn" data-rpos-step="1" tabindex="-1" aria-label="<?php echo rpos_t('rpos_receivings_qty_more'); ?>">+</button>
                            </div>
                        </td>
                        <td class="cart-pack">
                            <?php echo $cell_label('receivings_ship_pack'); ?>
                            <select name="receiving_quantity" class="tw-input tw-input-sm" aria-label="<?php echo rpos_t('receivings_ship_pack'); ?>">
                                <?php foreach ($item['packs'] as $value => $label) : ?>
                                    <option value="<?php echo rpos_e((string) $value); ?>"<?php echo (string) $value === $item['pack'] ? ' selected' : ''; ?>><?php echo rpos_e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>

                        <td class="cart-total"<?php echo $order_mode && !$show_prices ? ' data-empty' : ''; ?>><?php echo $cell_label('receivings_total'); ?><span class="cart-total-value"><?php echo $order_mode && !$show_prices ? '' : rpos_e($item['total']); ?></span></td>

                        <?php // no Update button (owner, 2026-10-24: "i don't think the update button per row is necessary"): a line updates as a field is left, on Enter, and on − / + ?>
                    </tr>
                    <?php if (!$order_mode) : // an order asks for items: no description, serial or expiry until they are received ?>
                    <tr class="cart-line-extra">
                        <?php if ($item['allow_alt_description']) : ?>
                            <td class="cart-extra-label"><label for="description_<?php echo $line_no; ?>"><?php echo rpos_e(\Radiance\Lang::line('sales_description_abbrv') . ':'); ?></label></td>
                        <?php endif; ?>
                        <td colspan="2" style="text-align: center;" class="cart-desc">
                            <?php if ($item['allow_alt_description']) : ?>
                                <input type="text" name="description" id="description_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['description']); ?>" class="<?php echo $cart_input; ?>" maxlength="<?php echo Receivings_rules::MAX_DESCRIPTION; ?>">
                            <?php elseif ($item['description'] !== '') : ?>
                                <?php echo rpos_e($item['description']); ?>
                            <?php else : ?>
                                <i><?php echo rpos_t('sales_no_description'); ?></i>
                            <?php endif; ?>
                        </td>
                        <?php if ($item['is_serialized']) : ?>
                            <td class="cart-extra-label"><label for="serial_<?php echo $line_no; ?>"><?php echo rpos_e(\Radiance\Lang::line('receivings_serial_abbrv') . ':'); ?></label></td>
                        <?php endif; ?>
                        <td colspan="2" style="text-align: center;" class="cart-serial">
                            <?php if ($item['is_serialized']) : ?>
                                <input type="text" name="serialnumber" id="serial_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['serialnumber']); ?>" class="<?php echo $cart_input; ?>" maxlength="<?php echo Receivings_rules::MAX_SERIAL; ?>">
                            <?php else : ?>
                                <i><?php echo rpos_t('receivings_no_serial'); ?></i>
                            <?php endif; ?>
                        </td>
                        <?php if ($item['is_serialized']) : ?>
                            <td class="cart-extra-label"><label for="exp_date_<?php echo $line_no; ?>"><?php echo rpos_e(\Radiance\Lang::line('receivings_expiration_date_abbrv') . ':'); ?></label></td>
                        <?php endif; ?>
                        <td colspan="1" style="text-align: center;" class="cart-exp"<?php echo $item['is_serialized'] ? '' : ' data-empty'; ?>>
                            <?php if ($item['is_serialized']) : ?>
                                <input type="date" name="exp_date" id="exp_date_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['exp_date']); ?>" min="<?php echo rpos_e($today); ?>" class="<?php echo $cart_input; ?>">
                            <?php endif; ?>
                        </td>
                        <td colspan="4" class="cart-pad"></td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    </div>
</div>

<?php // Overall Receiving ?>
<div id="overall_sale" class="tw-card phone:tw-mx-2 phone:tw-mt-3 phone:tw-w-auto phone:tw-float-none">
    <div class="tw-card-body tw-py-0">
        <?php if ($supplier !== null) : ?>
            <table class="sales_table_100">
                <tr>
                    <th style="width: 55%;"><?php echo rpos_t('receivings_supplier'); ?></th>
                    <th style="width: 45%; text-align: right;"><?php echo rpos_e($supplier['name']); ?></th>
                </tr>
                <?php if ($supplier['email'] !== '') : ?>
                    <tr>
                        <th style="width: 55%;"><?php echo rpos_t('receivings_supplier_email'); ?></th>
                        <th style="width: 45%; text-align: right;"><?php echo rpos_e($supplier['email']); ?></th>
                    </tr>
                <?php endif; ?>
                <?php if ($supplier['address'] !== '') : ?>
                    <tr>
                        <th style="width: 55%;"><?php echo rpos_t('receivings_supplier_address'); ?></th>
                        <th style="width: 45%; text-align: right;"><?php echo rpos_e($supplier['address']); ?></th>
                    </tr>
                <?php endif; ?>
                <?php if ($supplier['location'] !== '') : ?>
                    <tr>
                        <th style="width: 55%;"><?php echo rpos_t('receivings_supplier_location'); ?></th>
                        <th style="width: 45%; text-align: right;"><?php echo rpos_e($supplier['location']); ?></th>
                    </tr>
                <?php endif; ?>
            </table>

            <button type="button" class="tw-btn tw-btn-danger tw-btn-sm tw-my-[.5em]" id="remove_supplier_button" hx-post="<?php echo rpos_url('receivings/remove_supplier'); ?>"
                    title="<?php echo rpos_e(\Radiance\Lang::line('common_remove') . ' ' . \Radiance\Lang::line('suppliers_supplier')); ?>">
                <span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_e(\Radiance\Lang::line('common_remove') . ' ' . \Radiance\Lang::line('suppliers_supplier')); ?>
            </button>
        <?php else : ?>
            <form id="select_supplier_form" hx-post="<?php echo rpos_url('receivings/select_supplier'); ?>" autocomplete="off">
                <?php // rf-caption / rf-caption-label: what rpos-float.js gives this group on load (a caption above it) ?>
                <div class="form-group tw-form-group rf-caption" id="select_customer">
                    <label id="supplier_label" for="supplier" class="tw-form-label rf-caption-label"><?php echo rpos_t($order_mode ? 'rpos_orders_select_supplier' : 'receivings_select_supplier'); ?></label>
                    <div class="rpos-suggest-host">
                        <?php // the hint is the box's value (written back when the box is left, public/js/rpos-receivings.js) ?>
                        <input type="text" name="supplier" id="supplier" value="<?php echo rpos_t('receivings_start_typing_supplier_name'); ?>" class="tw-input tw-input-sm"
                               data-rpos-hint="<?php echo rpos_t('receivings_start_typing_supplier_name'); ?>" autocomplete="off" spellcheck="false"
                               role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="supplier_suggestions"
                               hx-get="<?php echo rpos_url('receivings/supplier_search'); ?>" hx-trigger="keyup changed delay:300ms" hx-target="#supplier_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                        <div id="supplier_suggestions" class="rpos-suggest" role="listbox" data-for="supplier"></div>
                    </div>

                    <?php // as the Sales register's New Customer (owner, 2026-10-25: "placement of new supplier is off", #71): full width under the box ?>
                    <div class="rpos-supplier-actions">
                    <?php echo str_replace('<button type="button"', '<button type="button" id="new_supplier_button"', Table_list::dialog_link(
                        rpos_url('suppliers/view'),
                        \Radiance\Lang::line('receivings_new_supplier'),
                        '<span class="glyphicon glyphicon-user">&nbsp;</span>' . rpos_t('receivings_new_supplier'),
                        ['submit' => \Radiance\Lang::line('common_submit')],
                        'button',
                        'tw-btn tw-btn-info tw-btn-sm modal-dlg'
                    )); ?>
                    </div>
                </div>
            </form>
        <?php endif; ?>

        <table class="sales_table_100" id="sale_totals">
            <tr>
                <?php if (!$requisition && !($order_mode && !$show_prices)) : ?>
                    <th style="width: 55%; font-size: 150%;"><?php echo rpos_t($order_mode ? 'rpos_orders_total' : 'sales_total'); ?></th>
                    <th style="width: 45%; font-size: 150%; text-align: right;"><span id="sale_total"><?php echo rpos_e($total); ?></span></th>
                <?php else : ?>
                    <th style="width: 55%;"></th>
                    <th style="width: 45%; text-align: right;"></th>
                <?php endif; ?>
            </tr>
        </table>

        <?php if ($cart_count > 0 && $order_mode) : ?>
            <div id="finish_sale">
                <form id="finish_receiving_form" class="rpos-recv-order-form" hx-post="<?php echo rpos_url('receivings/save_order'); ?>" hx-disabled-elt="#finish_receiving_button" autocomplete="off">
                    <input type="hidden" name="cart_version" value="<?php echo rpos_e($cart_version); ?>">
                    <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                        <label id="comment_label" for="comment"><?php echo rpos_t('rpos_orders_note'); ?></label>
                        <textarea name="comment" id="comment" class="tw-input tw-input-sm" rows="4" maxlength="<?php echo Order_rules::MAX_COMMENT; ?>"
                                  hx-post="<?php echo rpos_url('receivings/set_comment'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none"><?php echo rpos_e($comment); ?></textarea>
                        <p class="rpos-recv-order-hint"><?php echo rpos_t('rpos_orders_save_hint'); ?></p>

                        <button type="button" class="tw-btn tw-btn-sm tw-btn-danger tw-float-left tw-my-[.5em]" id="cancel_receiving_button"
                                hx-post="<?php echo rpos_url('receivings/cancel_receiving'); ?>" hx-target="#rpos-register" hx-confirm="<?php echo rpos_t('rpos_orders_confirm_clear'); ?>"><span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t('receivings_cancel_receiving'); ?></button>
                        <button type="submit" class="tw-btn tw-btn-sm tw-btn-success tw-float-right tw-my-[.5em]" id="finish_receiving_button"><span class="glyphicon glyphicon-ok">&nbsp;</span><?php echo rpos_t($order_link !== null ? 'rpos_orders_save_changes' : 'rpos_orders_save'); ?></button>
                    </div>
                </form>
            </div>
        <?php elseif ($cart_count > 0) : ?>
            <div id="finish_sale">
                <form id="finish_receiving_form" hx-post="<?php echo rpos_url($requisition ? 'receivings/requisition_complete' : 'receivings/complete'); ?>" hx-disabled-elt="#finish_receiving_button" autocomplete="off">
                    <input type="hidden" name="cart_version" value="<?php echo rpos_e($cart_version); ?>">
                    <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                        <label id="comment_label" for="comment"><?php echo rpos_t('common_comments'); ?></label>
                        <textarea name="comment" id="comment" class="tw-input tw-input-sm" rows="4"
                                  hx-post="<?php echo rpos_url('receivings/set_comment'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none"><?php echo rpos_e($comment); ?></textarea>

                        <?php if (!$requisition) : ?>
                            <div id="payment_details">
                                <table class="sales_table_100">
                                    <tr>
                                        <td><label for="recv_print_after_sale"><?php echo rpos_t('receivings_print_after_sale'); ?></label></td>
                                        <td>
                                            <input type="checkbox" name="recv_print_after_sale" id="recv_print_after_sale" value="1" class="tw-checkbox"<?php echo $print_after_sale ? ' checked' : ''; ?>
                                                   hx-post="<?php echo rpos_url('receivings/set_print_after_sale'); ?>" hx-trigger="change" hx-swap="none" hx-vals='js:{recv_print_after_sale: document.getElementById("recv_print_after_sale").checked}'>
                                        </td>
                                    </tr>
                                    <?php if ($mode === 'receive') : ?>
                                        <tr>
                                            <td><label for="recv_reference"><?php echo rpos_t('receivings_reference'); ?></label></td>
                                            <td>
                                                <input type="text" name="recv_reference" id="recv_reference" value="<?php echo rpos_e($reference); ?>" class="tw-input tw-input-sm" size="5" maxlength="<?php echo Receivings_rules::MAX_REFERENCE; ?>"
                                                       hx-post="<?php echo rpos_url('receivings/set_reference'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none">
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                    <tr>
                                        <td><label for="payment_types"><?php echo rpos_t('sales_payment'); ?></label></td>
                                        <td>
                                            <?php echo \Radiance\Picker::select('payment_type', (string) array_key_first($payment_options), $payment_options, ['id' => 'payment_types', 'width' => 'auto']); ?>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td><label for="amount_tendered"><?php echo rpos_t('sales_amount_tendered'); ?></label></td>
                                        <td>
                                            <input type="text" name="amount_tendered" id="amount_tendered" value="" class="tw-input tw-input-sm" size="5" inputmode="decimal">
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        <?php endif; ?>

                        <button type="button" class="tw-btn tw-btn-sm tw-btn-danger tw-float-left tw-my-[.5em]" id="cancel_receiving_button"
                                hx-post="<?php echo rpos_url('receivings/cancel_receiving'); ?>" hx-target="#rpos-register" hx-confirm="<?php echo rpos_t('receivings_confirm_cancel_receiving'); ?>"><span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t('receivings_cancel_receiving'); ?></button>
                        <button type="submit" class="tw-btn tw-btn-sm tw-btn-success tw-float-right tw-my-[.5em]" id="finish_receiving_button"><span class="glyphicon glyphicon-ok">&nbsp;</span><?php echo rpos_t('receivings_complete_receiving'); ?></button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>
