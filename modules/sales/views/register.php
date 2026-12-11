<?php
/*
 * The register: drawn from the money engine's
 * page ($page) and redrawn by HTMX after every action into #rpos-register (views/register_page.php).
 * Desktop: cart 70% / sale 29%; tablet (mobile:, < 992px) cart lines as cards beside the sale; phone (< 768px)
 * everything stacked with the fixed total bar. touch: = coarse pointer or phone (44px targets, 16px inputs).
 * Above it, the BIR machine this device is (#86), or, in a shop with machines, a notice for whoever may set one.
 * Tiles view (#188, core/RegisterView): the items as tiles to tap under "Find or scan" (the panel is kept across the
 * redraws, hx-preserve; ts/rpos-tiles.ts loads it from sales/tiles), and the sale's lines move into the sale's
 * column above its totals (the cards there at every width, public/css/rpos-tiles.css). Typing narrows the tiles in
 * place of the suggestions; a scan's Enter adds the item as always.
 */
use Radiance\Pos\Cart;
use Radiance\Pos\Line;
use Radiance\Pos\Num;

$touch_btn   = 'touch:tw-py-[11px]';
$touch_input = 'touch:tw-h-[44px] touch:tw-text-base';
$li          = 'mobile:!tw-float-none mobile:!tw-m-0';
$form_label  = 'sm:tw-mb-0 sm:tw-pt-[calc(var(--rpos-input-py)_+_1px)] sm:tw-text-right mobile:!tw-m-0 mobile:!tw-p-0';
$cart_input  = 'tw-input tw-input-sm mobile:tw-w-full mobile:tw-min-w-0 ' . $touch_input;
$cell_label  = 'tw-hidden mobile:tw-mb-0.5 mobile:tw-block mobile:tw-truncate mobile:tw-text-[11px] mobile:tw-font-bold mobile:tw-uppercase mobile:tw-tracking-wide mobile:tw-text-slate-500';
$card_btn    = 'mobile:tw-flex mobile:tw-h-11 mobile:tw-w-11 mobile:tw-items-center mobile:tw-justify-center mobile:tw-rounded-lg mobile:tw-text-lg';
$alert       = 'tw-alert tw-pr-[35px] phone:tw-mx-2 phone:tw-mb-2';

$lines = $page['lines'];
$shown = $page['display'];
$ui = $page['ui'];
$cart_count = count($lines);
$pos_mode = !empty($page['pos_mode']);
$cover = !empty($page['payments_cover_total']);
// Phone keypad for number fields; return mode keeps the full keyboard for the minus sign (no minus on the iOS pad)
$signed_inputmode = $mode === 'return' ? 'text' : 'decimal';
$selected_payment = $page['selected_payment_type'] ?? null;
if ($selected_payment === null || !isset($payment_options[$selected_payment])) {
    $selected_payment = (string) array_key_first($payment_options);
}
$tabindex = 0;
$money = static fn (?Num $n): string => $n === null ? '' : $display->currency($n);
$tiles_view = ($view ?? \Radiance\RegisterView::LIST) === \Radiance\RegisterView::TILES;
// #350: a return refused for its receipt or reason is said once, in its box beside the fields (below), not here too;
// every other message of the register stays here
$return_refused = $cart_count > 0 && !empty($page['return']) && $page['return']['error'] !== '';
?>
<div id="rpos-register-messages">
    <?php foreach ($messages as [$kind, $text]) : ?>
        <?php if ($text !== '' && !($return_refused && $kind === 'danger')) : ?>
            <div class="<?php echo $alert; ?> tw-alert-<?php echo $kind; ?>" role="<?php echo $kind === 'danger' ? 'alert' : 'status'; ?>"><?php echo rpos_e($text); ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>

<?php // the BIR machine this device is (#86): its sales take its invoice numbers ?>
<?php if ($machine !== null) : ?>
    <p id="rpos-register-machine" class="rpos-register-machine"><span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_sales_machine', (string) $machine['name']); ?></p>
<?php elseif ($machine_notice) : ?>
    <?php // to everyone on the register (#127): the way to Settings for whoever may set it, who to ask for anyone else ?>
    <div id="rpos-register-machine-notice" class="<?php echo $alert; ?> tw-alert-warning rpos-register-machine-notice" role="alert">
        <?php echo rpos_t('rpos_sales_machine_none'); ?>
        <?php if (!empty($machine_can_set)) : ?>
            <a href="<?php echo rpos_e(rpos_url('config/tab/tax') . '#rpos-machines'); ?>"><?php echo rpos_t('rpos_sales_machine_settings'); ?></a>
        <?php else : ?>
            <?php echo rpos_t('rpos_sales_machine_ask'); ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php // data-rpos-mode: Return mode hides the Tiles' own Add item too (public/css/rpos-sales.css; the panel is kept, hx-preserve) ?>
<div id="register_wrapper" data-rpos-mode="<?php echo rpos_e($mode); ?>" class="<?php echo $tiles_view ? 'rpos-register-tiles ' : ''; ?>tablet:tw-w-[59%] phone:tw-mx-2 phone:tw-w-auto phone:tw-float-none">

    <?php // Top register controls ?>
    <form id="mode_form" class="tw-card phone:tw-mb-2 phone:tw-rounded-xl" hx-post="<?php echo rpos_url('sales/change_mode'); ?>" hx-trigger="change">
        <div class="tw-card-body tw-p-[.7em]">
            <ul class="mobile:tw-flex mobile:tw-flex-wrap mobile:tw-items-center mobile:tw-gap-2">
                <li class="first_li tw-float-left <?php echo $li; ?> phone:tw-hidden">
                    <label for="rpos-mode" class="<?php echo $form_label; ?>"><?php echo rpos_t('sales_mode'); ?></label>
                </li>
                <li class="tw-float-left <?php echo $li; ?>">
                    <?php echo \Radiance\Picker::select('mode', (string) $mode, $modes, ['id' => 'rpos-mode']); ?>
                </li>
                <?php if (count($locations) > 1) : ?>
                    <li class="tw-float-left <?php echo $li; ?> phone:tw-hidden">
                        <label for="rpos-location" class="<?php echo $form_label; ?>"><?php echo rpos_t('sales_stock_location'); ?></label>
                    </li>
                    <li class="tw-float-left <?php echo $li; ?>">
                        <?php echo \Radiance\Picker::select('stock_location', (string) $location, $locations, ['id' => 'rpos-location']); ?>
                    </li>
                    <?php // phones: the selects take line 1, the buttons go to line 2 ?>
                    <li class="tw-hidden phone:tw-order-1 phone:tw-block phone:tw-h-0 phone:tw-basis-full" aria-hidden="true"></li>
                <?php endif; ?>

                <li class="tw-float-right <?php echo $li; ?> tablet:!tw-ml-auto phone:tw-order-2 phone:tw-min-w-0 phone:tw-flex-1">
                    <?php // a modal-dlg button, its list in the slide-over with a Close button (ts/rpos-dialog.ts) ?>
                    <?php echo str_replace('<button type="button"', '<button type="button" data-rpos-dialog-width="750" id="show_suspended_sales_button"', Table_list::dialog_link(
                        rpos_url('sales/suspended'),
                        \Radiance\Lang::line('sales_suspended_sales'),
                        '<span class="glyphicon glyphicon-align-justify">&nbsp;</span>' . rpos_t('sales_suspended_sales'),
                        [],
                        'button',
                        'tw-btn tw-btn-sm modal-dlg ' . $touch_btn . ' phone:tw-block phone:tw-w-full phone:tw-truncate phone:tw-px-1.5',
                        'rows'
                    )); ?>
                </li>

                <?php if ($can_takings) : ?>
                    <li class="tw-float-right <?php echo $li; ?> phone:tw-order-2 phone:tw-min-w-0 phone:tw-flex-1">
                        <a href="<?php echo rpos_url('sales/manage'); ?>" class="tw-btn tw-btn-primary tw-btn-sm <?php echo $touch_btn; ?> phone:tw-block phone:tw-w-full phone:tw-truncate phone:tw-px-1.5" id="sales_takings_button" title="<?php echo rpos_t('sales_takings'); ?>">
                            <span class="glyphicon glyphicon-list-alt">&nbsp;</span><?php echo rpos_t('sales_takings'); ?>
                        </a>
                    </li>
                <?php endif; ?>
<?php if (!empty($ewallet_button)) : /* #212: Cash count's Cash-in / Cash-out dialog, beside Daily Sales */ ?>
<?php \Radiance\Lang::load('rpos_ewallet'); ?>
                    <li class="tw-float-right <?php echo $li; ?> phone:tw-order-2 phone:tw-min-w-0 phone:tw-flex-1">
                        <?php echo str_replace('<button type="button"', '<button type="button" data-rpos-dialog-width="520" id="rpos_ewallet_button"', Table_list::dialog_link(
                            rpos_url('cashups/ewallet'),
                            \Radiance\Lang::line('rpos_ewallet_title'),
                            rpos_icon('wallet') . rpos_t('rpos_ewallet_button'),
                            [],
                            'button',
                            'tw-btn tw-btn-sm tw-btn-default ' . $touch_btn . ' phone:tw-block phone:tw-w-full phone:tw-truncate phone:tw-px-1.5'
                        )); ?>
                    </li>
<?php endif; ?>
                <?php // a touch screen (#246): On hold, Sales by day, Cash-in / Cash-out and Shortcuts in one "More" (rpos-sales.js) ?>
                <li class="tw-float-right <?php echo $li; ?> rpos-more phone:tw-order-2 phone:tw-min-w-0 phone:tw-flex-1" hidden data-rpos-more>
                    <button type="button" class="tw-btn tw-btn-sm tw-btn-default <?php echo $touch_btn; ?> rpos-more-btn phone:tw-block phone:tw-w-full" aria-haspopup="true" aria-expanded="false" data-rpos-more-open><?php echo rpos_icon('option-horizontal'); ?><?php echo rpos_t('rpos_sales_more'); ?></button>
                    <div class="rpos-more-menu" role="menu" hidden data-rpos-more-menu></div>
                </li>
            </ul>
        </div>
    </form>

    <form id="add_item_form" class="tw-card phone:tw-mb-2 phone:tw-rounded-xl" hx-post="<?php echo rpos_url('sales/add'); ?>" autocomplete="off">
        <div class="tw-card-body tw-p-[.7em]">
            <ul class="mobile:tw-flex mobile:tw-flex-wrap mobile:tw-items-center mobile:tw-gap-2">
                <li class="first_li tw-float-left <?php echo $li; ?> mobile:tw-basis-full">
                    <label for="item" class="<?php echo $form_label; ?>"><?php echo rpos_t('sales_find_or_scan_item_or_receipt'); ?></label>
                </li>
                <li class="rpos-suggest-host tw-float-left <?php echo $li; ?> mobile:tw-min-w-0 mobile:tw-flex-1">
                    <?php if ($tiles_view) : ?>
                        <?php // Tiles (#188): the text typed narrows the tiles (rpos-tiles.js, 300 ms after the last key); Enter adds what was typed or scanned ?>
                        <input type="text" name="item" id="item" value="" size="50" tabindex="<?php echo ++$tabindex; ?>"
                               class="tw-input tw-input-sm mobile:tw-w-full <?php echo $touch_input; ?> phone:tw-h-12"
                               autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go"
                               aria-controls="rpos-tiles" data-rpos-tiles-search
                               data-rpos-hint="<?php echo rpos_t('sales_start_typing_item_name'); ?>">
                    <?php else : ?>
                    <input type="text" name="item" id="item" value="" size="50" tabindex="<?php echo ++$tabindex; ?>"
                           class="tw-input tw-input-sm mobile:tw-w-full <?php echo $touch_input; ?> phone:tw-h-12"
                           autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go"
                           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="item_suggestions"
                           data-rpos-hint="<?php echo rpos_t('sales_start_typing_item_name'); ?>"
                           hx-get="<?php echo rpos_url('sales/item_search'); ?>" hx-trigger="keyup changed delay:300ms" hx-target="#item_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                    <div id="item_suggestions" class="rpos-suggest" role="listbox" data-for="item"></div>
                    <?php endif; ?>
                </li>
<?php // never in Return mode (owner, 2026-11-09): an item just made was never sold, so it is never returned ?>
<?php if (!empty($can_new_item) && $mode !== 'return') : ?>
                <li class="tw-float-right <?php echo $li; ?>">
                    <?php // the items module's form in the slide-over; saved, the item goes into the sale (ts/rpos-sales.ts) ?>
                    <?php echo str_replace('<button type="button"', '<button type="button" id="new_item_button"', Table_list::dialog_link(
                        rpos_url('items/view'),
                        \Radiance\Lang::line('sales_new_item'),
                        '<span class="glyphicon glyphicon-tag">&nbsp;</span>' . rpos_t('sales_new_item'),
                        ['submit' => \Radiance\Lang::line('common_submit'), 'new' => \Radiance\Lang::line('common_new')],
                        'button',
                        'tw-btn tw-btn-info tw-btn-sm tw-float-right modal-dlg mobile:!tw-float-none ' . $touch_btn . ' phone:tw-inline-flex phone:tw-h-12 phone:tw-items-center'
                    )); ?>
                </li>
                <?php endif; ?>
            </ul>
        </div>
    </form>

    <?php if ($tiles_view) : ?>
        <?php
        // the tiles (#188): the panel is drawn once and kept as the register redraws (hx-preserve); its host says the
        // register's branch, and the script loads the tiles again when it changes
        require __DIR__ . '/tiles_panel.php';
        ?>
    <?php endif; ?>

    <?php // Sale Items List (mobile: one card per line, newest first); Tiles: in the sale's column (below) ?>
    <?php ob_start(); ?>
    <table class="sales_table_100 mobile:tw-block mobile:tw-w-full" id="register">
        <thead class="mobile:tw-hidden">
            <tr>
                <th style="width: 5%;"><?php echo rpos_t('common_delete'); ?></th>
                <th style="width: 15%;"><?php echo rpos_t('sales_item_number'); ?></th>
                <th style="width: 30%;"><?php echo rpos_t('sales_item_name'); ?></th>
                <th style="width: 10%;"><?php echo rpos_t('sales_price'); ?></th>
                <th style="width: 15%;"><?php echo rpos_t('sales_quantity'); ?></th>
                <th style="width: 15%;"><?php echo rpos_t('sales_discount'); ?></th>
                <th style="width: 10%;"><?php echo rpos_t('sales_total'); ?></th>
            </tr>
        </thead>

        <?php if ($cart_count === 0) : ?>
            <tbody id="cart_contents" class="mobile:tw-block">
                <tr class="mobile:tw-block">
                    <td colspan="7" class="mobile:tw-block mobile:tw-bg-transparent mobile:tw-px-0 mobile:tw-pb-0 mobile:tw-pt-2">
                        <div class="tw-alert tw-alert-info tw-pr-[35px]"><?php echo rpos_t('sales_no_items_in_cart'); ?></div>
                    </td>
                </tr>
            </tbody>
        <?php else : ?>
            <?php foreach (array_reverse(array_keys($lines)) as $index) : ?>
                <?php
                $item = $lines[$index];
                $item_shown = $shown['lines'][$index];
                $line_no = (int) $item['line'];
                $edit_url = rpos_url('sales/edit_item/' . $line_no);
                $fixed = (int) $item['discount_type'] === Line::FIXED;
                // the discount as shown: fixed in currency, percent at 2 decimals
                $discount_value = $fixed ? $display->currency_no_money($item['discount']) : $display->decimals($item['discount']);
                $number = $item['item_number'] !== null && $item['item_number'] !== '' ? $item['item_number'] : (string) $item['item_id']; // DECISIONS Q3
                ?>
                <tbody class="cart-line-group mobile:tw-block" id="cart_<?php echo $line_no; ?>" data-line="<?php echo $line_no; ?>" data-item-id="<?php echo (int) $item['item_id']; ?>" data-qty="<?php echo rpos_e($item['quantity']->text()); ?>"
                       hx-post="<?php echo $edit_url; ?>" hx-trigger="change, keydown[key=='Enter'&&target.tagName=='INPUT']" hx-include="this" hx-sync="this:queue last">
                    <tr class="cart-line mobile:tw-mt-2.5 mobile:tw-grid mobile:tw-grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.5fr)_44px] mobile:tw-items-end mobile:tw-gap-x-2 mobile:tw-gap-y-1.5 mobile:tw-rounded-t-xl mobile:tw-border mobile:tw-border-b-0 mobile:tw-border-solid mobile:tw-border-slate-200 mobile:tw-bg-white mobile:tw-px-2.5 mobile:tw-pb-2 mobile:tw-pt-2.5 mobile:[&>td]:tw-bg-transparent mobile:[&>td]:tw-p-0 mobile:[&>td]:tw-text-left">
                        <td class="cart-del mobile:tw-col-start-4 mobile:tw-row-span-2 mobile:tw-row-start-1 mobile:tw-self-start mobile:tw-justify-self-end">
                            <button type="button" class="delete_item_button rpos-icon-btn touch:tw-cursor-pointer <?php echo $card_btn; ?> mobile:tw-bg-rose-50 mobile:tw-text-rose-600"
                                    hx-post="<?php echo rpos_url('sales/delete_item/' . $line_no); ?>" hx-sync="this:drop" title="<?php echo rpos_t('common_delete'); ?>" aria-label="<?php echo rpos_t('common_delete'); ?>">
                                <span class="glyphicon glyphicon-trash"></span>
                            </button>
                        </td>
                        <td class="cart-num mobile:tw-col-span-3 mobile:tw-col-start-1 mobile:tw-row-start-2 mobile:tw-self-start mobile:tw-text-xs mobile:tw-text-slate-500"><span class="tw-hidden mobile:tw-mr-1 mobile:tw-inline mobile:tw-text-[11px] mobile:tw-font-bold mobile:tw-uppercase mobile:tw-tracking-wide"><?php echo rpos_t('sales_item_number'); ?></span><?php echo rpos_e($number); ?></td>
                        <td class="cart-name mobile:tw-col-span-3 mobile:tw-col-start-1 mobile:tw-row-start-1 mobile:tw-self-start mobile:tw-break-words mobile:tw-text-[15px] mobile:tw-font-bold mobile:tw-leading-snug">
                            <?php echo rpos_e($item['name']); ?>
                            <br/>
                            <?php if ((int) $item['stock_type'] === Cart::HAS_STOCK) : ?>
                                <?php echo rpos_sales_t('rpos_sales_stock_in',$display->quantity($item['in_stock']), $stock_names[(int) $item['item_location']] ?? ''); ?>
                            <?php endif; ?>
                            <?php if (isset($item['special'])) : ?>
                                <?php
                                // the special discount on this line or why not (#99): the item's mark, its category's, or as the sale was rung
                                $rpos_s = $item['special'];
                                $rpos_why = $rpos_s['covered'] ? rpos_sales_line($rpos_s['vat_exempt'] ? 'rpos_sales_special_on_exempt' : 'rpos_sales_special_on', $rpos_s['code'])
                                    : match ($rpos_s['source']) {
                                        \Radiance\Pos\Coverage::FROM_ITEM => rpos_sales_line('rpos_sales_special_off_item', $rpos_s['code']),
                                        \Radiance\Pos\Coverage::FROM_CATEGORY => rpos_sales_line('rpos_sales_special_off_category', $rpos_s['code'], $rpos_s['category'] !== '' ? $rpos_s['category'] : '—'),
                                        default => rpos_sales_line('rpos_sales_special_off_saved', $rpos_s['code']),
                                    };
                                ?>
                                <span class="rpos-special rpos-special-<?php echo $rpos_s['covered'] ? 'on' : 'off'; ?>" data-rpos-special="<?php echo $rpos_s['covered'] ? 'on' : 'off'; ?>"><span class="glyphicon glyphicon-<?php echo $rpos_s['covered'] ? 'ok' : 'minus'; ?>" aria-hidden="true"></span> <?php echo rpos_e($rpos_why); ?></span>
                            <?php endif; ?>
                        </td>

                        <td class="cart-price mobile:tw-col-start-1 mobile:tw-row-start-3">
                            <span class="<?php echo $cell_label; ?>"><?php echo rpos_t('sales_price'); ?></span>
                            <?php if ($can_change_price) : ?>
                                <input type="text" name="price" autocomplete="off" value="<?php echo rpos_e($display->currency_no_money($item['price'])); ?>" class="<?php echo $cart_input; ?>" inputmode="decimal" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();" aria-label="<?php echo rpos_t('sales_price'); ?>">
                            <?php else : ?>
                                <?php echo rpos_e($item_shown['price']); ?>
                                <input type="hidden" name="price" value="<?php echo rpos_e($display->currency_no_money($item['price'])); ?>">
                            <?php endif; ?>
                        </td>

                        <td class="cart-qty mobile:tw-col-start-2 mobile:tw-row-start-3">
                            <span class="<?php echo $cell_label; ?>"><?php echo rpos_t('sales_quantity'); ?></span>
                            <?php if ($item['is_serialized']) : ?>
                                <?php echo rpos_e($item_shown['quantity']); ?>
                                <input type="hidden" name="quantity" value="<?php echo rpos_e($item['quantity']->text()); ?>">
                            <?php else : ?>
                                <?php // − and + beside it (owner, 2026-10-24: "qty add + and - buttons????"; ts/rpos.ts), out of the Tab path ?>
                                <div class="rpos-stepper">
                                    <button type="button" class="rpos-stepper-btn" data-rpos-step="-1" tabindex="-1" aria-label="<?php echo rpos_sales_t('rpos_sales_qty_less'); ?>">&minus;</button>
                                    <input type="text" name="quantity" value="<?php echo rpos_e($item_shown['quantity']); ?>" class="<?php echo $cart_input; ?>" inputmode="<?php echo $signed_inputmode; ?>" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();" aria-label="<?php echo rpos_t('sales_quantity'); ?>" autocomplete="off" data-rpos-stepper>
                                    <button type="button" class="rpos-stepper-btn" data-rpos-step="1" tabindex="-1" aria-label="<?php echo rpos_sales_t('rpos_sales_qty_more'); ?>">+</button>
                                </div>
                            <?php endif; ?>
                        </td>

                        <td class="cart-disc mobile:tw-col-span-2 mobile:tw-col-start-3 mobile:tw-row-start-3">
                            <span class="<?php echo $cell_label; ?>"><?php echo rpos_t('sales_discount'); ?></span>
                            <div class="rpos-discount tw-relative tw-table tw-border-separate mobile:tw-flex mobile:tw-w-full">
                                <input type="text" name="discount" autocomplete="off" value="<?php echo rpos_e($discount_value); ?>" class="tw-input tw-input-sm tw-relative tw-z-[2] tw-float-left tw-mb-0 tw-table-cell tw-w-full tw-rounded-r-none mobile:tw-float-none mobile:tw-w-auto mobile:tw-min-w-0 mobile:tw-flex-auto <?php echo $touch_input; ?>" inputmode="decimal" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();" aria-label="<?php echo rpos_t('sales_discount'); ?>">
                                <span class="tw-relative tw-table-cell tw-w-[1%] tw-whitespace-nowrap tw-align-middle mobile:tw-block mobile:tw-w-auto mobile:tw-flex-none">
                                    <button type="button" class="rpos-toggle<?php echo $fixed ? ' rpos-toggle-on' : ''; ?>" aria-pressed="<?php echo $fixed ? 'true' : 'false'; ?>"
                                            hx-post="<?php echo $edit_url; ?>" hx-include="closest tbody" hx-sync="this:drop" hx-vals='<?php echo rpos_e(json_encode(['discount_type' => $fixed ? '0' : '1'])); ?>'
                                            title="<?php echo rpos_e($fixed ? $currency_symbol : '%'); ?>"><b><?php echo rpos_e($fixed ? $currency_symbol : '%'); ?></b></button>
                                </span>
                            </div>
                        </td>

                        <td class="cart-total mobile:tw-col-span-3 mobile:tw-col-start-1 mobile:tw-row-start-4 mobile:tw-flex mobile:tw-min-h-touch mobile:tw-items-center mobile:tw-justify-between mobile:tw-gap-2 mobile:tw-border-0 mobile:tw-border-t mobile:tw-border-dashed mobile:tw-border-slate-200 mobile:!tw-pt-1.5 mobile:tw-text-[17px] mobile:tw-font-bold">
                            <span class="tw-hidden mobile:tw-block mobile:tw-text-[11px] mobile:tw-font-bold mobile:tw-uppercase mobile:tw-tracking-wide mobile:tw-text-slate-500"><?php echo rpos_t('sales_total'); ?></span>
                            <?php if ((int) $item['item_type'] === Cart::ITEM_AMOUNT_ENTRY) : ?>
                                <input type="text" name="discounted_total" aria-label="<?php echo rpos_t('sales_total'); ?>" autocomplete="off" value="<?php echo rpos_e($display->currency_no_money($item['discounted_total'])); ?>" class="<?php echo $cart_input; ?> mobile:tw-max-w-[60%]" inputmode="<?php echo $signed_inputmode; ?>" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();">
                            <?php else : ?>
                                <?php echo rpos_e($item_shown['discounted_total']); ?>
                            <?php endif; ?>
                        </td>
                        <?php // no Update button (owner, 2026-10-24: "i don't think the update button per row is necessary"): a line updates as a field is left, on Enter, and on − / + ?>
                    </tr>
                    <tr class="cart-line-extra mobile:tw-flex mobile:tw-flex-wrap mobile:tw-items-center mobile:tw-gap-x-2 mobile:tw-gap-y-1 mobile:tw-rounded-b-xl mobile:tw-border mobile:tw-border-t-0 mobile:tw-border-solid mobile:tw-border-slate-200 mobile:tw-bg-white mobile:tw-px-2.5 mobile:tw-pb-2.5 mobile:tw-text-xs mobile:tw-text-slate-500 mobile:[&>td]:tw-bg-transparent mobile:[&>td]:tw-p-0 mobile:[&>td]:tw-text-left mobile:[&>td:first-child]:tw-hidden mobile:[&>td:last-child]:tw-hidden">
                        <td> </td>
                        <?php // no alternate description to type any more (owner, 2026-11-08: "tanggalin na naten yung support for alt description") ?>
                        <td colspan="2" style="text-align: left;" class="cart-desc mobile:tw-flex-auto">
                            <?php if ($item['description'] !== '') : ?>
                                <?php echo rpos_e($item['description']); ?>
                            <?php else : ?>
                                <span class="rpos-no-desc"><?php echo rpos_t('sales_no_description'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="cart-extra-label"><?php echo $item['is_serialized'] ? rpos_t('sales_serial') : ''; ?></td>
                        <td colspan="4" style="text-align: left;" class="cart-serial mobile:tw-flex-auto"<?php echo $item['is_serialized'] ? '' : ' data-empty'; ?>>
                            <?php if ($item['is_serialized']) : ?>
                                <input type="text" name="serialnumber" value="<?php echo rpos_e($item['serialnumber']); ?>" class="<?php echo $cart_input; ?>" onclick="this.select();" maxlength="30" aria-label="<?php echo rpos_t('sales_serial'); ?>">
                            <?php endif; ?>
                        </td>
                        <td>&nbsp;</td>
                    </tr>
                </tbody>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <?php $rpos_lines = (string) ob_get_clean(); ?>
    <?php echo $tiles_view ? '' : $rpos_lines; ?>
</div>

<?php // Overall Sale ?>
<div id="overall_sale" class="tw-card <?php echo $tiles_view ? 'rpos-sale-tiles ' : ''; ?>tablet:tw-ml-[1%] tablet:tw-w-[40%] phone:tw-mx-2 phone:tw-mt-3 phone:tw-w-auto phone:tw-float-none phone:tw-scroll-mt-2 phone:tw-py-3">
    <div class="tw-card-body tw-py-0">
        <?php if ($customer !== null) : ?>
            <table class="sales_table_100">
                <tr>
                    <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_customer'); ?></th>
                    <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($customer['name']); ?></th>
                </tr>
                <?php if ($customer['email'] !== '') : ?>
                    <tr>
                        <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_customer_email'); ?></th>
                        <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($customer['email']); ?></th>
                    </tr>
                <?php endif; ?>
                <?php if ($customer['address'] !== '') : ?>
                    <tr>
                        <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_customer_address'); ?></th>
                        <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($customer['address']); ?></th>
                    </tr>
                <?php endif; ?>
                <?php if ($customer['location'] !== '') : ?>
                    <tr>
                        <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_customer_location'); ?></th>
                        <th scope="row" style="width: 45%; text-align: right;"><?php echo nl2br(rpos_e($customer['location'])); ?></th>
                    </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row" style="width: 55%;"><?php echo rpos_e(trim($customer['discount_code'] . ' ' . \Radiance\Lang::line('sales_customer_discount'))); ?></th>
                    <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($customer['discount']); ?></th>
                </tr>
                <?php if (!empty($customer['rewards'])) : ?>
                    <tr>
                        <th scope="row" style="width: 55%;"><?php echo rpos_t('rewards_package'); ?></th>
                        <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e((string) $customer['rewards']['package_name']); ?></th>
                    </tr>
                    <tr>
                        <th scope="row" style="width: 55%;"><?php echo rpos_t('customers_available_points'); ?></th>
                        <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e((string) $customer['rewards']['points']); ?></th>
                    </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_customer_total'); ?></th>
                    <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($customer['total']); ?></th>
                </tr>
            </table>

            <?php if (!empty($customer['buyer'])) : ?>
                <?php
                // The special-discount buyer (#85): the ID BIR names for the code, the name and the TIN, prefilled from the
                // customer (the ID from their last sale); each field is kept as typed (sales/set_buyer), and Complete sends
                // them too. A sale or invoice is refused without the ID number (the field is marked then).
                $buyer = $customer['buyer'];
                $missing = is_array($page['error'] ?? null) && ($page['error']['key'] ?? '') === 'rpos_sales_buyer_id_required';
                $buyer_input = static function (string $field, string $label, string $value, int $max, bool $required = false, bool $error = false, string $type = 'text') use ($touch_input): string {
                    $id = 'rpos-buyer-' . str_replace('_', '-', $field);

                    return '<div class="rpos-buyer-field' . ($error ? ' has-error' : '') . '">'
                        . '<label for="' . $id . '"' . ($required ? ' class="required"' : '') . '>' . rpos_e($label) . '</label>'
                        . '<input type="' . $type . '" name="buyer_' . $field . '" id="' . $id . '" value="' . rpos_e($value) . '"' . ($type === 'text' ? ' maxlength="' . $max . '"' : '')
                        . ' class="tw-input tw-input-sm ' . $touch_input . '" autocomplete="off" spellcheck="false"' . ($required ? ' aria-required="true"' : '') . ($error ? ' aria-invalid="true"' : '')
                        . ' hx-post="' . rpos_e(rpos_url('sales/set_buyer')) . '" hx-trigger="input changed delay:300ms, change" hx-swap="none" hx-sync="this:replace">'
                        . '</div>';
                };
                ?>
                <div id="rpos-buyer" class="rpos-buyer" data-rpos-buyer="<?php echo rpos_e($buyer['code']); ?>">
                    <p class="rpos-buyer-hint" id="rpos-buyer-hint"><?php echo rpos_e(\Radiance\Lang::line('rpos_sales_buyer_hint', $buyer['code'])); ?></p>
                    <?php echo $buyer_input('id_number', $buyer['id_label'], $buyer['id_number'], \Radiance\Pos\DiscountBuyer::ID_MAX, $buyer['required'], $missing); ?>
                    <?php echo $buyer_input('name', \Radiance\Lang::line('rpos_sales_buyer_name'), $buyer['name'], \Radiance\Pos\DiscountBuyer::NAME_MAX); ?>
                    <?php // BIR's own label (DECISIONS Q21) ?>
                    <?php echo $buyer_input('tin', 'TIN', $buyer['tin'], \Radiance\Pos\DiscountBuyer::TIN_MAX); ?>
                    <?php if ($buyer['code'] === 'SP') : ?>
                        <?php // Annex E-5 lists the child the goods are for (6 years or under) ?>
                        <?php echo $buyer_input('child_name', \Radiance\Lang::line('rpos_sales_buyer_child'), $buyer['child_name'], \Radiance\Pos\DiscountBuyer::NAME_MAX); ?>
                        <?php echo $buyer_input('child_birth_date', \Radiance\Lang::line('rpos_sales_buyer_child_birth'), $buyer['child_birth_date'], 10, false, false, 'date'); ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <button type="button" class="tw-btn tw-btn-danger tw-btn-sm tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-w-full" id="remove_customer_button" hx-post="<?php echo rpos_url('sales/remove_customer'); ?>"
                    title="<?php echo rpos_e(\Radiance\Lang::line('common_remove') . ' ' . \Radiance\Lang::line('customers_customer')); ?>">
                <span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_e(\Radiance\Lang::line('common_remove') . ' ' . \Radiance\Lang::line('customers_customer')); ?>
            </button>
        <?php else : ?>
            <form id="select_customer_form" hx-post="<?php echo rpos_url('sales/select_customer'); ?>" autocomplete="off">
                <div class="tw-clearfix" id="select_customer">
                    <label id="customer_label" for="customer" class="sm:tw-pt-[calc(var(--rpos-input-py)_+_1px)] sm:tw-text-right phone:!tw-mb-1.5 phone:!tw-mt-0 phone:tw-block" style="margin-bottom: 1em; margin-top: -1em;"><?php echo rpos_e(\Radiance\Lang::line('sales_select_customer') . ' ' . $customer_required); ?></label>
                    <div class="rpos-suggest-host">
                        <?php // the hint is the box's value, written back when the box is left (ts/rpos-sales.ts) ?>
                        <input type="text" name="customer" id="customer" value="<?php echo rpos_t('sales_start_typing_customer_name'); ?>" class="tw-input tw-input-sm <?php echo $touch_input; ?> phone:tw-mb-2"
                               data-rpos-hint="<?php echo rpos_t('sales_start_typing_customer_name'); ?>" autocomplete="off" spellcheck="false"
                               role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="customer_suggestions"
                               hx-get="<?php echo rpos_url('sales/customer_search'); ?>" hx-trigger="keyup changed delay:300ms" hx-target="#customer_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                        <div id="customer_suggestions" class="rpos-suggest" role="listbox" data-for="customer"></div>
                    </div>

                    <?php // owner, 2026-10-21: full width, side by side on desktop; one per row on phones ?>
                    <div class="radiance-customer-actions">
                        <?php // the customers module's own form (customers/view) in the slide-over; saved, the customer is chosen for the sale (ts/rpos-sales.ts) ?>
<?php if (!empty($can_new_customer)) : ?>
                        <?php echo str_replace('<button type="button"', '<button type="button" id="new_customer_button"', Table_list::dialog_link(
                            rpos_url('customers/view'),
                            \Radiance\Lang::line('sales_new_customer'),
                            '<span class="glyphicon glyphicon-user">&nbsp;</span>' . rpos_t('sales_new_customer'),
                            ['submit' => \Radiance\Lang::line('common_submit')],
                            'button',
                            'tw-btn tw-btn-info tw-btn-sm modal-dlg ' . $touch_btn
                        )); ?>
                        <?php endif; ?>
                        <?php echo str_replace('<button type="button"', '<button type="button" id="show_keyboard_help"', Table_list::dialog_link(
                            rpos_url('sales/help'),
                            \Radiance\Lang::line('sales_key_title'),
                            '<span class="glyphicon glyphicon-share-alt">&nbsp;</span>' . rpos_t('sales_key_help'),
                            [],
                            'button',
                            'tw-btn tw-btn-sm modal-dlg touch:tw-hidden',
                            'rows'
                        )); ?>
                    </div>
                </div>
            </form>
        <?php endif; ?>

        <?php if ($tiles_view) : ?>
            <?php // Tiles (#188): the sale's lines beside the tiles, above its totals, newest first ?>
            <div class="rpos-ticket" id="rpos-ticket">
                <?php if ($cart_count > 0) : ?>
                    <p class="rpos-ticket-caption"><?php echo rpos_t('rpos_sales_tiles_ticket'); ?></p>
                <?php endif; ?>
                <?php echo $rpos_lines; ?>
            </div>
        <?php endif; ?>

        <table class="sales_table_100 phone:tw-scroll-mt-2" id="sale_totals">
            <tr>
                <th scope="row" style="width: 55%;"><?php echo rpos_e(str_replace('%1', (string) $page['item_count'], \Radiance\Lang::line('sales_quantity_of_items'))); ?></th>
                <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($page['total_units']->text()); ?></th>
            </tr>
            <tr>
                <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_sub_total'); ?></th>
                <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($shown['subtotal']); ?></th>
            </tr>

            <?php if (!empty($page['vat_exempt'])) : ?>
                <tr><th colspan="2" style="width: 100%;" id="rpos-vat-exempt"><?php echo rpos_t('rpos_sales_vat_exempt'); ?></th></tr>
            <?php endif; ?>
            <?php if (isset($page['special']) && $page['special']['covered'] < $page['special']['lines']) : ?>
                <?php // some lines are not covered by the special discount (#99): said once, under the subtotal ?>
                <tr><td colspan="2" id="rpos-special-summary" class="rpos-special-summary"><?php echo rpos_sales_t('rpos_sales_special_summary', $page['special']['code'], (string) $page['special']['covered'], (string) $page['special']['lines']); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($page['taxes'] as $tax) : ?>
                <tr>
                    <th scope="row" style="width: 55%;"><?php echo rpos_e($tax['tax_rate']->float14()->text() . '% ' . $tax['tax_group']); ?></th>
                    <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($display->currency_tax($tax['sale_tax_amount'])); ?></th>
                </tr>
            <?php endforeach; ?>

            <tr>
                <th scope="row" style="width: 55%; font-size: 150%"><?php echo rpos_t('sales_total_amount'); ?></th>
                <th scope="row" style="width: 45%; font-size: 150%; text-align: right;"><span id="sale_total"><?php echo rpos_e($shown['total']); ?></span></th>
            </tr>
        </table>

        <?php if ($cart_count > 0) : ?>
            <table class="sales_table_100" id="payment_totals">
                <tr>
                    <th scope="row" style="width: 55%;"><?php echo rpos_t('sales_payments_received'); ?></th>
                    <th scope="row" style="width: 45%; text-align: right;"><?php echo rpos_e($shown['payments_total']); ?></th>
                </tr>
                <tr>
                    <th scope="row" style="width: 55%; font-size: 150%; color: red;"><?php echo rpos_t('sales_change_amount'); ?></th>
                    <th scope="row" style="width: 45%; font-size: 150%; text-align: right; color: red;"><span id="sale_amount_due"><?php echo rpos_e($shown['amount_due']); ?></span></th>
                </tr>
            </table>

            <?php
            // what check_payment_type() switches to as the payment type changes
            $payment_state = [
                'cash_mode' => (string) ($page['cash_mode'] ?? ''),
                'total' => $shown['total'],
                'non_cash_total' => $shown['non_cash_total'] ?? $shown['total'],
                'amount_due' => $shown['amount_due'],
                'cash_amount_due' => $shown['cash_amount_due'] ?? $shown['amount_due'],
                'tendered' => $ui['amount_tendered'],
                'tendered_cash' => $ui['amount_tendered_cash_mode'],
                'giftcard' => \Radiance\Lang::line('sales_giftcard'),
                'cash' => \Radiance\Lang::line('sales_cash'),
                'label_tendered' => \Radiance\Lang::line('sales_amount_tendered'),
                'label_giftcard' => \Radiance\Lang::line('sales_giftcard_number'),
                'signed_inputmode' => $signed_inputmode,
            ];
            ?>
            <div id="payment_details" class="phone:tw-float-none phone:tw-rounded-xl phone:tw-p-2.5 phone:[&_td]:tw-py-1 phone:[&_td]:tw-pl-0 phone:[&_td]:tw-pr-1 phone:[&_td]:tw-align-middle" data-payment="<?php echo rpos_e(json_encode($payment_state, JSON_UNESCAPED_UNICODE)); ?>">
                <form id="add_payment_form" hx-post="<?php echo rpos_url('sales/add_payment'); ?>" autocomplete="off">
                    <table role="presentation" class="sales_table_100">
                        <tr>
                            <td><label for="payment_types"><?php echo rpos_t('sales_payment'); ?></label></td>
                            <td>
                                <?php echo \Radiance\Picker::select('payment_type', (string) $selected_payment, $payment_options, ['id' => 'payment_types', 'disabled' => $cover]); ?>
                            </td>
                        </tr>
                        <tr>
                            <td><label for="amount_tendered" id="amount_tendered_label"><?php echo rpos_t('sales_amount_tendered'); ?></label></td>
                            <td>
                                <div class="rpos-suggest-host">
                                    <input type="text" name="amount_tendered" id="amount_tendered" class="tw-input tw-input-sm <?php echo $touch_input; ?>" size="5" tabindex="<?php echo ++$tabindex; ?>" onclick="this.select();"
                                           value="<?php echo rpos_e($cover ? '0' : $ui['amount_tendered']); ?>" inputmode="<?php echo $signed_inputmode; ?>"<?php echo $cover ? ' disabled' : ''; ?>
                                           hx-get="<?php echo rpos_url('sales/giftcard_search'); ?>" hx-trigger="keyup[this.dataset.giftcard==='1'] changed delay:300ms" hx-target="#giftcard_suggestions" hx-swap="innerHTML" hx-sync="this:replace">
                                    <div id="giftcard_suggestions" class="rpos-suggest" role="listbox" data-for="amount_tendered"></div>
                                </div>
                            </td>
                        </tr>
                    </table>
                </form>

                <?php if (!empty($page['return'])) : ?>
                    <?php
                    // #350 (owner, 2026-11-15: "Cashiers keep Return + alert"): a return (Return mode, or a minus line in a
                    // sale) names its original receipt and why, here beside Complete. Each field is kept as typed
                    // (sales/set_return, the three sent together, as the buyer's fields are: never on the form, whose
                    // children would inherit it); a scan's Enter (or a typed one) in the receipt box checks them against
                    // the receipt now (sales/check_return; no button: the cashier's flow gains only the fields); Complete
                    // sends them and the server checks them again. The field to fix is marked. The three fields come in
                    // the register's own Tab order, after the payment's and before Complete.
                    $return = $page['return'];
                    $return_keep = ' hx-post="' . rpos_e(rpos_url('sales/set_return')) . '" hx-include="#rpos-return-form" hx-swap="none" hx-sync="this:replace"';
                    $return_bad = static fn (string $field): bool => $return['error'] === $field || ($return['error'] === 'both' && $field !== 'text');
                    $return_reasons = ['' => \Radiance\Lang::line('rpos_return_reason_choose'), 'wrong_item' => \Radiance\Lang::line('rpos_return_reason_wrong_item'),
                        'defective' => \Radiance\Lang::line('rpos_return_reason_defective'), 'changed_mind' => \Radiance\Lang::line('rpos_return_reason_changed_mind'),
                        'exchange' => \Radiance\Lang::line('rpos_return_reason_exchange'), 'other' => \Radiance\Lang::line('rpos_return_reason_other')];
                    ?>
                    <div id="rpos-return" class="rpos-return">
                        <form id="rpos-return-form" hx-post="<?php echo rpos_url('sales/check_return'); ?>" hx-trigger="keydown[key=='Enter'] from:#rpos-return-receipt" autocomplete="off">
                            <p class="rpos-return-title"><?php echo rpos_icon('receipt-text'); ?><?php echo rpos_t('rpos_return_heading'); ?></p>
                            <p class="rpos-return-help" id="rpos-return-help"><?php echo rpos_t('rpos_return_help'); ?></p>
                            <?php
                            // what the register said of these fields, said here beside them (a refusal only here: the
                            // register's top is out of sight on a phone or a tablet)
                            $return_said = '';
                            foreach ($messages as [$return_kind, $return_text]) {
                                if ($return_said === '' && (($return['error'] !== '' && $return_kind === 'danger') || ($return['checked'] && $return_kind === 'success'))) {
                                    $return_said = (string) $return_text;
                                }
                            }
                            ?>
                            <?php if ($return_said !== '') : ?>
                                <p class="rpos-return-said <?php echo $return['error'] !== '' ? 'is-error' : 'is-ok'; ?>" id="rpos-return-said" role="<?php echo $return['error'] !== '' ? 'alert' : 'status'; ?>"><?php echo rpos_icon($return['error'] !== '' ? 'circle-alert' : 'circle-check'); ?><?php echo rpos_e($return_said); ?></p>
                            <?php endif; ?>
                            <div class="rpos-return-field<?php echo $return_bad('receipt') ? ' has-error' : ''; ?>">
                                <label for="rpos-return-receipt" class="required"><?php echo rpos_t('rpos_return_receipt_label'); ?></label>
                                <input type="text" name="return_receipt" id="rpos-return-receipt" value="<?php echo rpos_e($return['receipt']); ?>" maxlength="<?php echo \Radiance\Pos\Returns::RECEIPT_MAX; ?>"
                                       placeholder="<?php echo rpos_t('rpos_return_receipt_hint'); ?>" class="tw-input tw-input-sm <?php echo $touch_input; ?>" tabindex="<?php echo ++$tabindex; ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" enterkeyhint="go"
                                       aria-required="true" aria-describedby="rpos-return-help"<?php echo $return_bad('receipt') ? ' aria-invalid="true"' : ''; ?>
                                       <?php echo $return_keep; ?> hx-trigger="input changed delay:300ms, change">
                            </div>
                            <div class="rpos-return-field<?php echo $return_bad('reason') ? ' has-error' : ''; ?>">
                                <?php // a tap on the label puts the cashier on the picker's button, as the plugin does (ts/rpos-picker.ts) ?>
                                <label for="rpos-return-reason" class="required"><?php echo rpos_t('rpos_return_reason_label'); ?></label>
                                <?php // the picker's hidden select sends its change event: kept from here. As wide as the two boxes ?>
                                <div<?php echo $return_keep; ?> hx-trigger="change"><?php echo \Radiance\Picker::select('return_reason', (string) $return['code'], $return_reasons, ['id' => 'rpos-return-reason', 'width' => '100%', 'tabindex' => ++$tabindex]); ?></div>
                            </div>
                            <div class="rpos-return-field<?php echo $return_bad('text') ? ' has-error' : ''; ?>">
                                <label for="rpos-return-text"><?php echo rpos_t('rpos_return_text_label'); ?></label>
                                <input type="text" name="return_text" id="rpos-return-text" value="<?php echo rpos_e($return['text']); ?>" maxlength="<?php echo \Radiance\Pos\Returns::TEXT_MAX; ?>"
                                       placeholder="<?php echo rpos_t('rpos_return_text_hint'); ?>" class="tw-input tw-input-sm <?php echo $touch_input; ?>" tabindex="<?php echo ++$tabindex; ?>" autocomplete="off"<?php echo $return_bad('text') ? ' aria-invalid="true"' : ''; ?>
                                       <?php echo $return_keep; ?> hx-trigger="input changed delay:300ms, change">
                            </div>
                        </form>
                    </div>
                <?php endif; ?>

                <?php if ($cover) : ?>
                    <?php
                    // Only in sale or return mode; a Due payment needs a customer (Due is not offered, Q1)
                    $due_payment = false;
                    foreach ($page['payments'] as $payment) {
                        $due_payment = $due_payment || $payment['payment_type'] === \Radiance\Lang::line('sales_due');
                    }
                    ?>
                    <?php if ($pos_mode && (!$due_payment || $customer !== null)) : ?>
                        <button type="button" class="tw-btn tw-btn-sm tw-btn-success tw-float-right tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-mb-1 phone:tw-mt-2.5 phone:tw-block phone:tw-w-full phone:!tw-float-none phone:tw-py-[13px] phone:tw-text-base" id="finish_sale_button" tabindex="<?php echo ++$tabindex; ?>"
                                hx-post="<?php echo rpos_url('sales/complete'); ?>" hx-include="#rpos-buyer, #rpos-return-form" hx-disabled-elt="this"><span class="glyphicon glyphicon-ok">&nbsp;</span><?php echo rpos_t('sales_complete_sale'); ?></button>
                    <?php endif; ?>
                <?php else : ?>
                    <button type="submit" form="add_payment_form" class="tw-btn tw-btn-sm tw-btn-success tw-float-right tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-mb-1 phone:tw-mt-2.5 phone:tw-block phone:tw-w-full phone:!tw-float-none phone:tw-py-[13px] phone:tw-text-base" id="add_payment_button" tabindex="<?php echo ++$tabindex; ?>"><span class="glyphicon glyphicon-credit-card">&nbsp;</span><?php echo rpos_t('sales_add_payment'); ?></button>
                <?php endif; ?>

                <?php if (count($page['payments']) > 0) : ?>
                    <table class="sales_table_100" id="payment_list">
                        <thead>
                            <tr>
                                <th style="width: 10%;"><?php echo rpos_t('common_delete'); ?></th>
                                <th style="width: 60%;"><?php echo rpos_t('sales_payment_type'); ?></th>
                                <th style="width: 20%;"><?php echo rpos_t('sales_payment_amount'); ?></th>
                            </tr>
                        </thead>
                        <tbody id="payment_contents">
                            <?php foreach ($page['payments'] as $payment) : ?>
                                <tr>
                                    <td>
                                        <button type="button" class="delete_payment_button rpos-icon-btn touch:tw-cursor-pointer phone:tw-inline-flex phone:tw-h-11 phone:tw-w-11 phone:tw-items-center phone:tw-justify-center phone:tw-text-lg phone:tw-text-rose-600"
                                                hx-post="<?php echo rpos_url('sales/delete_payment'); ?>" hx-vals='<?php echo rpos_e(json_encode(['payment_id' => (string) $payment['key']], JSON_UNESCAPED_UNICODE)); ?>'
                                                title="<?php echo rpos_t('common_delete'); ?>" aria-label="<?php echo rpos_t('common_delete'); ?>"><span class="glyphicon glyphicon-trash"></span></button>
                                    </td>
                                    <td><?php echo rpos_e($payment['payment_type']); ?></td>
                                    <td style="text-align: right;"><?php echo rpos_e($money($payment['payment_amount'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div id="buttons_sale" class="phone:tw-mt-2 phone:tw-flex phone:tw-gap-2">
                <button type="button" class="tw-btn tw-btn-sm tw-float-left tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-m-0 phone:tw-flex-1 phone:!tw-float-none" id="suspend_sale_button"
                        hx-post="<?php echo rpos_url('sales/suspend'); ?>"><span class="glyphicon glyphicon-align-justify">&nbsp;</span><?php echo rpos_t('sales_suspend_sale'); ?></button>
                <?php if (!$pos_mode && $customer !== null) : ?>
                    <button type="button" class="tw-btn tw-btn-sm tw-btn-success tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-m-0 phone:tw-flex-1" id="finish_invoice_quote_button"
                            hx-post="<?php echo rpos_url('sales/complete'); ?>" hx-include="#rpos-buyer, #rpos-return-form" hx-disabled-elt="this"><span class="glyphicon glyphicon-ok">&nbsp;</span><?php echo rpos_e($mode_label); ?></button>
                <?php endif; ?>
                <button type="button" class="tw-btn tw-btn-sm tw-btn-danger tw-float-right tw-my-[.5em] <?php echo $touch_btn; ?> phone:tw-m-0 phone:tw-flex-1 phone:!tw-float-none" id="cancel_sale_button"
                        hx-post="<?php echo rpos_url('sales/cancel'); ?>" hx-confirm="<?php echo rpos_t('sales_confirm_cancel_sale'); ?>"><span class="glyphicon glyphicon-remove">&nbsp;</span><?php echo rpos_t('sales_cancel_sale'); ?></button>
            </div>

            <?php if ($cover || !$pos_mode) : ?>
                <div class="tw-mx-auto tw-clearfix tw-px-[15px]" id="rpos-sale-extras">
                    <div class="tw-row">
                        <div>
                            <div class="tw-relative tw-float-left tw-min-h-px tw-w-full">
                                <label for="comment" id="comment_label"><?php echo rpos_t('common_comments'); ?></label>
                                <textarea name="comment" id="comment" class="tw-input tw-input-sm touch:tw-text-base" rows="2"
                                          hx-post="<?php echo rpos_url('sales/set_comment'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none"><?php echo rpos_e($comment); ?></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="tw-row">
                        <div>
                            <div class="tw-relative tw-float-left tw-min-h-px tw-w-1/2 tw-px-[15px]">
                                <label for="sales_print_after_sale" class="tw-relative tw-my-[10px] tw-block phone:tw-m-0 phone:tw-flex phone:tw-min-h-touch phone:tw-items-center phone:tw-gap-2">
                                    <input type="checkbox" name="sales_print_after_sale" id="sales_print_after_sale" value="1" class="tw-absolute -tw-ml-5 phone:tw-static phone:tw-m-0 phone:tw-h-[22px] phone:tw-w-[22px]"<?php echo $print_after_sale ? ' checked' : ''; ?>
                                           hx-post="<?php echo rpos_url('sales/set_print_after_sale'); ?>" hx-trigger="change" hx-swap="none" hx-vals='js:{sales_print_after_sale: document.getElementById("sales_print_after_sale").checked}'>
                                    <?php echo rpos_t('sales_print_after_sale'); ?>
                                </label>
                            </div>
                            <?php if ($customer !== null && $customer['email'] !== '' && $can_mail) : ?>
                                <div class="tw-relative tw-float-left tw-min-h-px tw-w-1/2 tw-px-[15px]">
                                    <label for="email_receipt" class="tw-relative tw-my-[10px] tw-block phone:tw-m-0 phone:tw-flex phone:tw-min-h-touch phone:tw-items-center phone:tw-gap-2">
                                        <input type="checkbox" name="email_receipt" id="email_receipt" value="1" class="tw-absolute -tw-ml-5 phone:tw-static phone:tw-m-0 phone:tw-h-[22px] phone:tw-w-[22px]"<?php echo $email_receipt ? ' checked' : ''; ?>
                                               hx-post="<?php echo rpos_url('sales/set_email_receipt'); ?>" hx-trigger="change" hx-swap="none" hx-vals='js:{email_receipt: document.getElementById("email_receipt").checked}'>
                                        <?php echo rpos_t('sales_email_receipt'); ?>
                                    </label>
                                </div>
                            <?php endif; ?>
                            <?php if ($mode === 'sale_work_order') : ?>
                                <div class="tw-relative tw-float-left tw-min-h-px tw-w-1/2 tw-px-[15px]">
                                    <label for="price_work_orders" class="tw-relative tw-my-[10px] tw-block phone:tw-m-0 phone:tw-flex phone:tw-min-h-touch phone:tw-items-center phone:tw-gap-2">
                                        <input type="checkbox" name="price_work_orders" id="price_work_orders" value="1" class="tw-absolute -tw-ml-5 phone:tw-static phone:tw-m-0 phone:tw-h-[22px] phone:tw-w-[22px]"<?php echo !empty($page['price_work_orders']) ? ' checked' : ''; ?>
                                               hx-post="<?php echo rpos_url('sales/set_price_work_orders'); ?>" hx-trigger="change" hx-swap="none" hx-vals='js:{price_work_orders: document.getElementById("price_work_orders").checked}'>
                                        <?php echo rpos_t('sales_include_prices'); ?>
                                    </label>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($mode === 'sale_invoice' && $invoice_enabled) : ?>
                        <div class="tw-row">
                            <div>
                                <div class="tw-relative tw-float-left tw-min-h-px tw-w-1/2 tw-px-[15px]">
                                    <label for="sales_invoice_number" class="tw-relative tw-my-[10px] tw-block phone:tw-m-0 phone:tw-flex phone:tw-min-h-touch phone:tw-items-center phone:tw-gap-2"><?php echo rpos_t('sales_invoice_enable'); ?></label>
                                </div>
                                <div class="tw-relative tw-float-left tw-min-h-px tw-w-1/2 tw-px-[15px]">
                                    <div class="tw-relative tw-table tw-border-separate">
                                        <span class="tw-table-cell tw-w-[1%] tw-whitespace-nowrap tw-rounded-l-btn-sm tw-border tw-border-r-0 tw-border-solid tw-border-[color:var(--rpos-input-border)] tw-bg-slate-50 tw-px-[10px] tw-py-[5px] tw-text-center tw-align-middle tw-text-[12px] tw-font-normal tw-leading-none">#</span>
                                        <input type="text" name="sales_invoice_number" id="sales_invoice_number" value="<?php echo rpos_e((string) ($page['invoice_number'] ?? '')); ?>" maxlength="32"
                                               class="tw-input tw-input-sm tw-relative tw-z-[2] tw-float-left tw-mb-0 tw-table-cell tw-w-full tw-rounded-l-none <?php echo $touch_input; ?>"
                                               hx-post="<?php echo rpos_url('sales/set_invoice_number'); ?>" hx-trigger="input changed delay:300ms" hx-swap="none">
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($cart_count > 0) : ?>
    <?php // Phone only: keeps the total in view and jumps to the payment section ?>
    <a href="#sale_totals" class="mobile-pay-bar tw-hidden phone:tw-fixed phone:tw-inset-x-0 phone:tw-bottom-0 phone:tw-z-[1020] phone:tw-flex phone:tw-min-h-[56px] phone:tw-items-center phone:tw-justify-between phone:tw-gap-3 phone:tw-bg-slate-900 phone:tw-px-3.5 phone:tw-pb-[calc(8px_+_env(safe-area-inset-bottom,0px))] phone:tw-pt-2 phone:tw-text-white phone:tw-no-underline phone:tw-shadow-[0_-8px_24px_-8px_rgba(15,23,42,.45)] phone:tw-rounded-t-2xl phone:hover:tw-text-white phone:hover:tw-no-underline phone:focus:tw-text-white" data-scroll-to="<?php echo $tiles_view ? 'rpos-ticket' : 'sale_totals'; ?>">
        <span class="tw-text-[20px] tw-font-bold"><?php echo rpos_e($shown['total']); ?></span>
        <span class="tw-whitespace-nowrap tw-rounded-full tw-bg-emerald-500 tw-px-4 tw-py-[9px] tw-text-[15px] tw-font-bold"><?php echo rpos_t($cover ? 'sales_complete_sale' : 'sales_add_payment'); ?> <span class="glyphicon glyphicon-chevron-down"></span></span>
    </a>
<?php endif; ?>
