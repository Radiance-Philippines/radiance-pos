<?php
/*
 * The receiving screen (RadOSPOS views/receivings/receiving.php, same structure, ids and classes as the cashier's
 * register it is built like): the mode and the stock source / destination, the item box, the lines, then the
 * supplier, the total and the finish form. Redrawn by HTMX after every action into #rpos-register
 * (views/register_page.php). Desktop: lines 70% / receiving 29%; tablet (< 992px) the lines as cards beside the
 * receiving; phone (< 768px) everything stacked with the fixed total bar. touch: = coarse pointer or phone (44px
 * targets, 16px inputs).
 *
 * Cost (Wholesale) and SRP (Retail) columns show with receivings_change_price; they can be typed with the items module
 * too, outside a requisition (C-017). There is no discount box (C-018). The line total is the engine's (C-020: RadOSPOS
 * showed SRP x whole packs x whole quantity).
 */
$touch_btn   = 'touch:tw-py-[11px]';
$touch_input = 'touch:tw-h-[44px] touch:tw-text-base';
$li          = 'mobile:!tw-float-none mobile:!tw-m-0';
$form_label  = 'sm:tw-mb-0 sm:tw-pt-[calc(var(--ospos-input-py)_+_1px)] sm:tw-text-right mobile:!tw-m-0 mobile:!tw-p-0';
$cart_input  = 'tw-input tw-input-sm ' . $touch_input;
$alert       = 'tw-alert tw-pr-[35px] phone:tw-mx-2 phone:tw-mb-2';
$card_btn    = 'mobile:tw-flex mobile:tw-h-11 mobile:tw-w-11 mobile:tw-items-center mobile:tw-justify-center mobile:tw-rounded-lg mobile:tw-text-lg';

$cart_count = count($lines);
$requisition = $mode === 'requisition';
// phone keypad for number boxes; return mode keeps the full keyboard for the minus sign (no minus on the iOS pad)
$quantity_inputmode = $mode === 'return' ? 'text' : 'decimal';
$columns = $show_prices ? 9 : 7;
$tabindex = 0;
?>
<div id="rpos-register-messages">
    <?php foreach ($messages as [$kind, $text]) : ?>
        <?php if ($text !== '') : ?>
            <div class="<?php echo $alert; ?> tw-alert-<?php echo $kind; ?>" role="<?php echo $kind === 'danger' ? 'alert' : 'status'; ?>"><?php echo rpos_e($text); ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>

<div id="register_wrapper" class="tablet:tw-w-[59%] phone:tw-mx-2 phone:tw-w-auto phone:tw-float-none">

    <?php // Top register controls ?>
    <form id="mode_form" class="tw-card phone:tw-mb-2 phone:tw-rounded-xl" hx-post="<?php echo rpos_url('receivings/change_mode'); ?>" hx-trigger="change">
        <div class="tw-card-body tw-p-[.7em]">
            <ul class="rpos-recv-modes mobile:tw-flex mobile:tw-flex-wrap mobile:tw-items-center mobile:tw-gap-2">
                <li class="first_li tw-float-left <?php echo $li; ?>">
                    <label for="rpos-mode" class="<?php echo $form_label; ?>"><?php echo rpos_t('receivings_mode'); ?></label>
                </li>
                <li class="tw-float-left <?php echo $li; ?>">
                    <select name="mode" id="rpos-mode" class="rpos-picker">
                        <?php foreach ($modes as $value => $label) : ?>
                            <option value="<?php echo rpos_e($value); ?>"<?php echo $value === $mode ? ' selected' : ''; ?>><?php echo rpos_e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </li>

                <?php if ($show_locations) : ?>
                    <li class="rpos-recv-break" aria-hidden="true"></li>
                    <li class="tw-float-left <?php echo $li; ?>">
                        <label for="rpos-stock-source" class="<?php echo $form_label; ?>"><?php echo rpos_t('receivings_stock_source'); ?></label>
                    </li>
                    <li class="tw-float-left <?php echo $li; ?>">
                        <select name="stock_source" id="rpos-stock-source" class="rpos-picker">
                            <?php foreach ($locations as $id => $name) : ?>
                                <option value="<?php echo (int) $id; ?>"<?php echo $id === $source ? ' selected' : ''; ?>><?php echo rpos_e($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </li>

                    <?php if ($requisition) : ?>
                        <li class="rpos-recv-break" aria-hidden="true"></li>
                        <li class="tw-float-left <?php echo $li; ?>">
                            <label for="rpos-stock-destination" class="<?php echo $form_label; ?>"><?php echo rpos_t('receivings_stock_destination'); ?></label>
                        </li>
                        <li class="tw-float-left <?php echo $li; ?>">
                            <select name="stock_destination" id="rpos-stock-destination" class="rpos-picker">
                                <?php foreach ($locations as $id => $name) : ?>
                                    <option value="<?php echo (int) $id; ?>"<?php echo $id === $destination ? ' selected' : ''; ?>><?php echo rpos_e($name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </li>
                    <?php endif; ?>
                <?php endif; ?>
            </ul>
        </div>
    </form>

    <form id="add_item_form" class="tw-card phone:tw-mb-2 phone:tw-rounded-xl" hx-post="<?php echo rpos_url('receivings/add'); ?>" autocomplete="off">
        <div class="tw-card-body tw-p-[.7em]">
            <ul class="mobile:tw-flex mobile:tw-flex-wrap mobile:tw-items-center mobile:tw-gap-2">
                <li class="first_li tw-float-left <?php echo $li; ?> mobile:tw-basis-full">
                    <label for="item" class="<?php echo $form_label; ?>"><?php echo rpos_t($mode === 'return' ? 'receivings_find_or_scan_item_or_receipt' : 'receivings_find_or_scan_item'); ?></label>
                </li>
                <li class="rpos-suggest-host tw-float-left <?php echo $li; ?> mobile:tw-min-w-0 mobile:tw-flex-1">
                    <input type="text" name="item" id="item" value="" size="50" tabindex="<?php echo ++$tabindex; ?>"
                           class="tw-input tw-input-sm mobile:tw-w-full <?php echo $touch_input; ?> phone:tw-h-12"
                           autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go"
                           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="item_suggestions"
                           placeholder="<?php echo rpos_t('sales_start_typing_item_name'); ?>"
                           hx-get="<?php echo rpos_url('receivings/stock_item_search'); ?>" hx-trigger="keyup changed delay:300ms" hx-target="#item_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                    <div id="item_suggestions" class="rpos-suggest" role="listbox" data-for="item"></div>
                </li>
                <li class="tw-float-right <?php echo $li; ?>">
                    <?php // RadOSPOS: the items module's form in the slide-over; saved, the item goes into the receiving (public/js/rpos-receivings.js) ?>
                    <?php echo str_replace('<button type="button"', '<button type="button" id="new_item_button"', Table_list::dialog_link(
                        rpos_url('items/view'),
                        \Radiance\Lang::line('sales_new_item'),
                        '<span class="glyphicon glyphicon-tag">&nbsp;</span>' . rpos_t('sales_new_item'),
                        ['submit' => \Radiance\Lang::line('common_submit'), 'new' => \Radiance\Lang::line('common_new')],
                        'button',
                        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg mobile:!tw-float-none ' . $touch_btn . ' phone:tw-inline-flex phone:tw-h-12 phone:tw-items-center'
                    )); ?>
                </li>
            </ul>
        </div>
    </form>

    <?php // Receiving Items List (mobile: one card per line, newest first) ?>
    <table class="sales_table_100 rpos-recv-cart" id="register">
        <thead>
            <tr>
                <th style="width:5%;"><?php echo rpos_t('common_delete'); ?></th>
                <th style="width:15%;"><?php echo rpos_t('sales_item_number'); ?></th>
                <th style="width:23%;"><?php echo rpos_t('receivings_item_name'); ?></th>
                <?php if ($show_prices) : ?>
                    <th style="width:10%;"><?php echo rpos_t('receivings_cost'); ?></th>
                    <th style="width:10%;"><?php echo rpos_t('receivings_srp'); ?></th>
                <?php endif; ?>
                <th style="width:8%;"><?php echo rpos_t('receivings_quantity'); ?></th>
                <th style="width:10%;"><?php echo rpos_t('receivings_ship_pack'); ?></th>
                <th style="width:10%;"><?php echo rpos_t('receivings_total'); ?></th>
                <th style="width:5%;"><?php echo rpos_t('receivings_update'); ?></th>
            </tr>
        </thead>

        <?php if ($cart_count === 0) : ?>
            <tbody id="cart_contents">
                <tr>
                    <td colspan="<?php echo $columns; ?>" class="rpos-recv-empty">
                        <div class="tw-alert tw-alert-info tw-pr-[35px]"><?php echo rpos_t('sales_no_items_in_cart'); ?></div>
                    </td>
                </tr>
            </tbody>
        <?php else : ?>
            <?php foreach (array_reverse($lines) as $item) : ?>
                <?php
                $line_no = $item['line'];
                $edit_url = rpos_url('receivings/edit_item/' . $line_no);
                ?>
                <tbody class="cart-line-group<?php echo $show_prices ? ' rpos-recv-priced' : ''; ?>" id="cart_<?php echo $line_no; ?>" data-line="<?php echo $line_no; ?>"
                       hx-post="<?php echo $edit_url; ?>" hx-trigger="change, keydown[key=='Enter'&&target.tagName=='INPUT']" hx-include="this" hx-sync="this:queue last">
                    <tr class="cart-line">
                        <td class="cart-del">
                            <button type="button" class="delete_item_button rpos-icon-btn touch:tw-cursor-pointer <?php echo $card_btn; ?>"
                                    hx-post="<?php echo rpos_url('receivings/delete_item/' . $line_no); ?>" hx-sync="this:drop" title="<?php echo rpos_t('common_delete'); ?>" aria-label="<?php echo rpos_t('common_delete'); ?>">
                                <span class="glyphicon glyphicon-trash"></span>
                            </button>
                        </td>
                        <td class="cart-num"><span class="rpos-cell-label rpos-cell-label-inline"><?php echo rpos_t('sales_item_number'); ?></span><?php echo rpos_e($item['number']); ?></td>
                        <td class="cart-name" style="text-align:center;">
                            <span class="rpos-recv-name"><?php echo rpos_e($item['name']); ?></span><br />
                            <span class="rpos-recv-stock"><?php echo rpos_e($item['in_stock']); ?></span>
                        </td>

                        <?php if ($show_prices) : ?>
                            <?php if ($can_change_price) : ?>
                                <td class="cart-cost">
                                    <label class="rpos-cell-label" for="cost_<?php echo $line_no; ?>"><?php echo rpos_t('receivings_cost'); ?></label>
                                    <input type="text" name="cost" id="cost_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['cost_input']); ?>" class="<?php echo $cart_input; ?>" inputmode="decimal" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();">
                                </td>
                                <td class="cart-srp">
                                    <label class="rpos-cell-label" for="srp_<?php echo $line_no; ?>"><?php echo rpos_t('receivings_srp'); ?></label>
                                    <input type="text" name="srp" id="srp_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['srp_input']); ?>" class="<?php echo $cart_input; ?>" inputmode="decimal" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();">
                                </td>
                            <?php else : ?>
                                <td class="cart-cost">
                                    <span class="rpos-cell-label"><?php echo rpos_t('receivings_cost'); ?></span>
                                    <?php echo rpos_e($display->currency($item['cost'])); ?>
                                </td>
                                <td class="cart-srp">
                                    <span class="rpos-cell-label"><?php echo rpos_t('receivings_srp'); ?></span>
                                    <?php echo rpos_e($display->currency($item['srp'])); ?>
                                </td>
                            <?php endif; ?>
                        <?php endif; ?>

                        <td class="cart-qty">
                            <label class="rpos-cell-label" for="quantity_<?php echo $line_no; ?>"><?php echo rpos_t('receivings_quantity'); ?></label>
                            <input type="text" name="quantity" id="quantity_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['quantity_input']); ?>" class="<?php echo $cart_input; ?>" inputmode="<?php echo $quantity_inputmode; ?>" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();">
                        </td>
                        <td class="cart-pack">
                            <label class="rpos-cell-label" for="pack_<?php echo $line_no; ?>"><?php echo rpos_t('receivings_ship_pack'); ?></label>
                            <select name="receiving_quantity" id="pack_<?php echo $line_no; ?>" class="tw-input tw-input-sm <?php echo $touch_input; ?>">
                                <?php foreach ($item['packs'] as $value => $label) : ?>
                                    <option value="<?php echo rpos_e((string) $value); ?>"<?php echo (string) $value === $item['pack'] ? ' selected' : ''; ?>><?php echo rpos_e($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>

                        <td class="cart-total">
                            <span class="rpos-cell-label"><?php echo rpos_t('receivings_total'); ?></span>
                            <span class="rpos-recv-line-total"><?php echo rpos_e($item['total']); ?></span>
                        </td>

                        <td class="cart-upd">
                            <button type="button" class="rpos-icon-btn rpos-refresh <?php echo $card_btn; ?>" hx-post="<?php echo $edit_url; ?>" hx-include="closest tbody" hx-sync="this:drop"
                                    title="<?php echo rpos_t('receivings_update'); ?>" aria-label="<?php echo rpos_t('receivings_update'); ?>"><span class="glyphicon glyphicon-refresh"></span></button>
                        </td>
                    </tr>
                    <tr class="cart-line-extra">
                        <?php if ($item['allow_alt_description']) : ?>
                            <td class="cart-extra-label"><label for="description_<?php echo $line_no; ?>"><?php echo rpos_e(\Radiance\Lang::line('sales_description_abbrv') . ':'); ?></label></td>
                        <?php endif; ?>
                        <td colspan="2" class="cart-extra-value" style="text-align: center;">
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
                        <td colspan="2" class="cart-extra-value" style="text-align: center;">
                            <?php if ($item['is_serialized']) : ?>
                                <input type="text" name="serialnumber" id="serial_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['serialnumber']); ?>" class="<?php echo $cart_input; ?>" maxlength="<?php echo Receivings_rules::MAX_SERIAL; ?>">
                            <?php else : ?>
                                <i><?php echo rpos_t('receivings_no_serial'); ?></i>
                            <?php endif; ?>
                        </td>
                        <?php if ($item['is_serialized']) : ?>
                            <td class="cart-extra-label"><label for="exp_date_<?php echo $line_no; ?>"><?php echo rpos_e(\Radiance\Lang::line('receivings_expiration_date_abbrv') . ':'); ?></label></td>
                            <td colspan="1" class="cart-extra-value" style="text-align: center;">
                                <input type="date" name="exp_date" id="exp_date_<?php echo $line_no; ?>" value="<?php echo rpos_e($item['exp_date']); ?>" min="<?php echo rpos_e($today); ?>" class="<?php echo $cart_input; ?> datepicker">
                            </td>
                        <?php else : ?>
                            <td colspan="1" class="cart-extra-fill"></td>
                        <?php endif; ?>
                        <td colspan="4" class="cart-extra-fill"></td>
                    </tr>
                </tbody>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
</div>

<?php // Overall Receiving ?>
<div id="overall_sale" class="tw-card tablet:tw-ml-[1%] tablet:tw-w-[40%] phone:tw-mx-2 phone:tw-mt-3 phone:tw-w-auto phone:tw-float-none phone:tw-scroll-mt-2 phone:tw-py-3">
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

            <button type="button" class="tw-btn tw-btn-danger tw-btn-sm tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-w-full" id="remove_supplier_button" hx-post="<?php echo rpos_url('receivings/remove_supplier'); ?>"
                    title="<?php echo rpos_e(\Radiance\Lang::line('common_remove') . ' ' . \Radiance\Lang::line('suppliers_supplier')); ?>">
                <span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_e(\Radiance\Lang::line('common_remove') . ' ' . \Radiance\Lang::line('suppliers_supplier')); ?>
            </button>
        <?php else : ?>
            <form id="select_supplier_form" class="tw-clearfix" hx-post="<?php echo rpos_url('receivings/select_supplier'); ?>" autocomplete="off">
                <div class="form-group tw-form-group" id="select_customer">
                    <label id="supplier_label" for="supplier" class="tw-form-label sm:tw-pt-[calc(var(--ospos-input-py)_+_1px)] phone:!tw-mb-1.5 phone:!tw-mt-0 phone:tw-block" style="margin-bottom: 1em; margin-top: -1em;"><?php echo rpos_t('receivings_select_supplier'); ?></label>
                    <div class="rpos-suggest-host">
                        <input type="text" name="supplier" id="supplier" value="" class="tw-input tw-input-sm <?php echo $touch_input; ?> phone:tw-mb-2"
                               placeholder="<?php echo rpos_t('receivings_start_typing_supplier_name'); ?>" autocomplete="off" spellcheck="false"
                               role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="supplier_suggestions"
                               hx-get="<?php echo rpos_url('receivings/supplier_search'); ?>" hx-trigger="keyup changed delay:300ms" hx-target="#supplier_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                        <div id="supplier_suggestions" class="rpos-suggest" role="listbox" data-for="supplier"></div>
                    </div>

                    <?php echo str_replace('<button type="button"', '<button type="button" id="new_supplier_button"', Table_list::dialog_link(
                        rpos_url('suppliers/view'),
                        \Radiance\Lang::line('receivings_new_supplier'),
                        '<span class="glyphicon glyphicon-user">&nbsp;</span>' . rpos_t('receivings_new_supplier'),
                        ['submit' => \Radiance\Lang::line('common_submit')],
                        'button',
                        'tw-btn tw-btn-info tw-btn-sm modal-dlg tw-my-[.5em] ' . $touch_btn . ' phone:tw-w-full'
                    )); ?>
                </div>
            </form>
        <?php endif; ?>

        <table class="sales_table_100 phone:tw-scroll-mt-2" id="sale_totals">
            <tr>
                <?php if (!$requisition) : ?>
                    <th style="width: 55%; font-size: 150%;"><?php echo rpos_t('sales_total'); ?></th>
                    <th style="width: 45%; font-size: 150%; text-align: right;"><span id="sale_total"><?php echo rpos_e($total); ?></span></th>
                <?php else : ?>
                    <th style="width: 55%;"></th>
                    <th style="width: 45%; text-align: right;"></th>
                <?php endif; ?>
            </tr>
        </table>

        <?php if ($cart_count > 0) : ?>
            <div id="finish_sale">
                <form id="finish_receiving_form" hx-post="<?php echo rpos_url($requisition ? 'receivings/requisition_complete' : 'receivings/complete'); ?>" hx-disabled-elt="#finish_receiving_button" autocomplete="off">
                    <input type="hidden" name="cart_version" value="<?php echo rpos_e($cart_version); ?>">
                    <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
                        <label id="comment_label" for="comment"><?php echo rpos_t('common_comments'); ?></label>
                        <textarea name="comment" id="comment" class="tw-input tw-input-sm touch:tw-text-base" rows="4"
                                  hx-post="<?php echo rpos_url('receivings/set_comment'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none"><?php echo rpos_e($comment); ?></textarea>

                        <?php if (!$requisition) : ?>
                            <div id="payment_details" class="phone:tw-float-none phone:tw-rounded-xl phone:tw-p-2.5">
                                <table class="sales_table_100">
                                    <tr>
                                        <td><label for="recv_print_after_sale"><?php echo rpos_t('receivings_print_after_sale'); ?></label></td>
                                        <td>
                                            <input type="checkbox" name="recv_print_after_sale" id="recv_print_after_sale" value="1" class="tw-checkbox rpos-recv-check"<?php echo $print_after_sale ? ' checked' : ''; ?>
                                                   hx-post="<?php echo rpos_url('receivings/set_print_after_sale'); ?>" hx-trigger="change" hx-swap="none" hx-vals='js:{recv_print_after_sale: document.getElementById("recv_print_after_sale").checked}'>
                                        </td>
                                    </tr>
                                    <?php if ($mode === 'receive') : ?>
                                        <tr>
                                            <td><label for="recv_reference"><?php echo rpos_t('receivings_reference'); ?></label></td>
                                            <td>
                                                <input type="text" name="recv_reference" id="recv_reference" value="<?php echo rpos_e($reference); ?>" class="tw-input tw-input-sm <?php echo $touch_input; ?>" size="5" maxlength="<?php echo Receivings_rules::MAX_REFERENCE; ?>"
                                                       hx-post="<?php echo rpos_url('receivings/set_reference'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none">
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                    <tr>
                                        <td><label for="payment_types"><?php echo rpos_t('sales_payment'); ?></label></td>
                                        <td>
                                            <select name="payment_type" id="payment_types" class="rpos-picker rpos-picker-full">
                                                <?php foreach ($payment_options as $value => $label) : ?>
                                                    <option value="<?php echo rpos_e($value); ?>"><?php echo rpos_e($label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td><label for="amount_tendered"><?php echo rpos_t('sales_amount_tendered'); ?></label></td>
                                        <td>
                                            <input type="text" name="amount_tendered" id="amount_tendered" value="" class="tw-input tw-input-sm <?php echo $touch_input; ?>" size="5" inputmode="decimal">
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        <?php endif; ?>

                        <div id="rpos-recv-buttons" class="phone:tw-mt-2 phone:tw-flex phone:tw-gap-2">
                            <button type="button" class="tw-btn tw-btn-sm tw-btn-danger tw-float-left tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-m-0 phone:tw-flex-1 phone:!tw-float-none" id="cancel_receiving_button"
                                    hx-post="<?php echo rpos_url('receivings/cancel_receiving'); ?>" hx-target="#rpos-register" hx-confirm="<?php echo rpos_t('receivings_confirm_cancel_receiving'); ?>"><span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t('receivings_cancel_receiving'); ?></button>
                            <button type="submit" class="tw-btn tw-btn-sm tw-btn-success tw-float-right tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-m-0 phone:tw-flex-1 phone:!tw-float-none" id="finish_receiving_button"><span class="glyphicon glyphicon-ok">&nbsp;</span><?php echo rpos_t('receivings_complete_receiving'); ?></button>
                        </div>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($cart_count > 0) : ?>
    <?php // Phone only: keeps the total in view and jumps to the finish form ?>
    <a href="#sale_totals" class="mobile-pay-bar tw-hidden phone:tw-fixed phone:tw-inset-x-0 phone:tw-bottom-0 phone:tw-z-[1020] phone:tw-flex phone:tw-min-h-[56px] phone:tw-items-center phone:tw-justify-between phone:tw-gap-3 phone:tw-bg-slate-900 phone:tw-px-3.5 phone:tw-pb-[calc(8px_+_env(safe-area-inset-bottom,0px))] phone:tw-pt-2 phone:tw-text-white phone:tw-no-underline phone:tw-shadow-[0_-8px_24px_-8px_rgba(15,23,42,.45)] phone:tw-rounded-t-2xl phone:hover:tw-text-white phone:hover:tw-no-underline phone:focus:tw-text-white" data-scroll-to="sale_totals">
        <span class="tw-text-[20px] tw-font-bold"><?php echo $requisition ? rpos_t('receivings_requisition') : rpos_e($total); ?></span>
        <span class="tw-whitespace-nowrap tw-rounded-full tw-bg-emerald-500 tw-px-4 tw-py-[9px] tw-text-[15px] tw-font-bold"><?php echo rpos_t('receivings_complete_receiving'); ?> <span class="glyphicon glyphicon-chevron-down"></span></span>
    </a>
<?php endif; ?>
