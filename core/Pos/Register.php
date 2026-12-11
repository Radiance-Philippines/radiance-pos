<?php
namespace Radiance\Pos;

/**
 * The sales register: what a cashier does on a sale that lives between requests (this object's state: the Cart, the
 * Payments with their cash rounding flags, the customer, the register mode, the document numbers). Each public
 * action is one request and returns the page shown after it (a view model: amounts as Num, what the page prints in
 * 'display', the register's Complete button and amount field in 'ui'), or null when the page shows nothing. Totals come
 * from Totals, taxes from Tax, the saved rows from SaveRows, numbers from Numbering.
 *
 * Gift cards are charged min(amount due, card value) and refused for another customer's card or an unknown one
 * (behaviour 19); reward points likewise up to the customer's points; a Cash payment adds the cash rounding
 * difference as a "Cash Adjustment" payment (behaviour 15); the change is refunded from the Cash payment, or a
 * Cash row of 0.00 is added for it.
 *
 * A customer with a discount code (SC, PWD, NAAC, Solo Parent: DiscountBuyer) is a special-discount buyer (#85): the
 * customer panel asks for the ID number BIR names for the code, the name and the TIN (buyer()), and a sale or invoice
 * is completed only with the ID number typed, as the discount is given only on seeing the ID; the sale then keeps
 * them (SaveRows::discount_buyer). A return is never refused for it: it gives a discount back.
 *
 * The special discount, and the VAT exemption, go only on the lines the code covers (#99, Coverage: the item's mark,
 * else its category's, else covered): a line it does not cover is sold as to anyone else (the shop's default discount,
 * its VAT kept). With no mark every line is covered, as every sale was before. A sale with a line its code did not
 * cover keeps how each item was rung (SaveRows::coverage), and a line of such a sale brought back (a return by receipt,
 * a resumed sale, a reprint) keeps it too.
 */
final class Register
{
    public Shop $shop;
    public Cart $cart;
    public Payments $payments;
    public int $customer_id = -1;
    public ?string $mode = null;
    public ?int $sale_type = null;
    public int $sale_id = -1;
    public ?string $invoice_number = null;
    public ?string $quote_number = null;
    public ?string $work_order_number = null;
    public string $comment = '';
    public ?string $selected_payment_type = null;
    public ?Num $giftcard_remainder = null;
    public ?Num $rewards_remainder = null;
    public ?string $price_work_orders = null;
    public ?int $suspended_id = null;
    public int $location = 1;
    public int $employee = -1;
    /** In return mode, the receipt ("POS 123") the lines came from: a machine's return document names it (#86) */
    public ?int $return_of = null;
    /**
     * #350: a return's two fields as the cashier typed them beside Complete (Returns): the original receipt (its POS number,
     * scanned or typed; a receipt scanned in Return mode fills it), the reason's code and its words
     */
    public string $return_receipt = '';
    public string $return_code = '';
    public string $return_text = '';
    /**
     * #350: the return rules (Returns::check before a return completes, and its record, log and alert), set by the register
     * page for each request; off for the engine's own tests and the seeds, which ring returns as before
     */
    public bool $return_rules = false;
    /**
     * The branches the employee sells from (Sales::open: their sales grants), every line's branch checked against them
     * on Complete (Aikido: a shared quote or work order resumed from another branch); null: any, as the engine's tests
     * @var list<int>|null
     */
    public ?array $sell_from = null;
    /** The device's BIR machine (#86), set by the page for each request, never kept with the sale: null = none */
    public ?MachineCounter $machine = null;
    /**
     * The special-discount buyer as the cashier typed it in the customer panel (null: not typed, buyer() shows the
     * customer's own), and the code of a saved sale's record brought back with it (a return by receipt, a restored
     * sale resumed): that sale's buyer stays the one it was given to
     */
    public ?string $buyer_code = null;
    public ?string $buyer_id = null;
    public ?string $buyer_name = null;
    public ?string $buyer_tin = null;
    public ?string $buyer_child = null;
    public ?string $buyer_child_birth = null;

    private Tax $tax;
    private Totals $totals;
    private Display $display;
    /** #99, for this request: "item_id|code" => Store::discount_coverage(), and the sale's special code */
    private array $coverage_cache = [];
    private ?array $code_memo = null;

    public function __construct(private Store $store, private int $person_id, private \DateTimeImmutable $now)
    {
        $this->boot();
        $this->cart = new Cart($this->shop, $this->store);
        $this->payments = new Payments($this->shop);
    }

    /**
     * A request starts: the settings are read again (a document number taken changes them), a switch of a feature the
     * admin has off for the shop as off (#326, core/Features::effective: invoices, quotes and work orders)
     */
    private function boot(): void
    {
        $this->shop = new Shop(\Radiance\Features::effective($this->store->config()));
        $this->tax = new Tax($this->shop, $this->store);
        $this->totals = new Totals($this->shop);
        $this->display = new Display($this->shop);
        $this->coverage_cache = [];
        $this->code_memo = null;
        if (isset($this->payments)) {
            $this->payments->use_shop($this->shop);
        }
        if (isset($this->cart)) {
            $lines = $this->cart->lines;
            $this->cart = new Cart($this->shop, $this->store);
            $this->cart->lines = $lines;
        }
    }

    /** How this shop shows and reads amounts (for the page drawn around the view model) */
    public function display(): Display
    {
        return $this->display;
    }

    // =====================================================================================================
    // Cashier actions (Sales controller)
    // =====================================================================================================

    public function index(): array
    {
        $this->boot();

        return $this->reload();
    }

    public function select_customer(string $customer_id): array
    {
        $this->boot();
        $customer = $this->active_customer($customer_id);
        if ($customer !== null) {
            if ((int) $customer_id !== $this->customer_id) {
                $this->forget_buyer();
                $this->forget_rung();
                $this->forget_customer_payments();
            }
            $this->customer_id = (int) $customer_id;
            // a special-discount customer's discount goes only on the lines its code covers (#99)
            $this->cart->apply_customer_discount(Schema::num('customers', 'discount', $customer['discount']), (int) $customer['discount_type'],
                $this->special_code() === '' ? null : fn (Line $line): bool => $this->covered($line));
        }

        return $this->reload();
    }

    /** A customer the register may choose or charge points to: one still on the books (Aikido: a deleted one never) */
    private function active_customer(int|string|null $customer_id): ?array
    {
        $customer = $this->store->customer($customer_id);

        return $customer === null || (int) ($customer['deleted'] ?? 0) === 1 ? null : $customer;
    }

    public function change_mode(string $mode): array
    {
        $this->boot();
        $this->mode = $mode;
        if ($mode !== 'return') {
            $this->return_of = null;
        }
        $this->sale_type = match ($mode) {
            'sale' => SaveRows::SALE_TYPE_POS,
            'sale_quote' => SaveRows::SALE_TYPE_QUOTE,
            'sale_work_order' => SaveRows::SALE_TYPE_WORK_ORDER,
            'sale_invoice' => SaveRows::SALE_TYPE_INVOICE,
            default => SaveRows::SALE_TYPE_RETURN,
        };
        $this->payments->clear();

        return $this->reload();
    }

    public function set_comment(string $comment): ?array
    {
        $this->comment = $comment;

        return null;
    }

    public function set_invoice_number(?string $number): ?array
    {
        $this->invoice_number = $number;

        return null;
    }

    /** #350: a return's receipt and reason as typed beside Complete (kept until the sale ends; checked at Complete) */
    public function set_return(string $receipt, string $code, string $text): ?array
    {
        $this->return_receipt = mb_substr(trim($receipt), 0, Returns::RECEIPT_MAX);
        $this->return_code = in_array($code, Returns::REASONS, true) ? $code : '';
        $this->return_text = mb_substr(Returns::line($text), 0, Returns::TEXT_MAX * 2);

        return null;
    }

    /**
     * #350: the return's receipt and reason checked now, against what the cart returns (a scan's or a typed Enter in the
     * receipt box): the register again with what to fix, or that they match
     */
    public function check_return(): array
    {
        $this->boot();
        if (!Returns::is_return($this->get_mode(), $this->cart->lines)) {
            return $this->reload();
        }
        $checked = Returns::check($this->store, $this->return_receipt, $this->return_code, $this->return_text, $this->cart->lines, $this->shop->on('invoice_enable'));
        if ($checked['error'] !== null) {
            return $this->reload(['error' => ['key' => $checked['error']['key'], 'args' => $checked['error']['args']], 'return_error' => $checked['error']['field']]);
        }

        return $this->reload(['success' => ['key' => 'rpos_return_ok', 'args' => ['POS ' . $checked['link']['of']]], 'return_checked' => true]);
    }

    public function set_price_work_orders(?string $value): ?array
    {
        $this->price_work_orders = $value;

        return null;
    }

    public function set_payment_type(?string $type): array
    {
        $this->boot();
        $this->selected_payment_type = $type;

        return $this->reload();
    }

    /** Sales::add(): an item (id or number), a kit ("KIT 1" or its number), or in return mode a receipt ("POS 1") */
    public function add(string $item): array
    {
        $this->boot();
        $data = [];
        $default_discount = Num::of($this->shop->get('default_sales_discount'));
        $default_type = (int) $this->shop->get('default_sales_discount_type');
        $discount = $default_discount;
        $discount_type = $default_type;
        if ($this->customer_id !== -1) {
            $customer = $this->store->customer($this->customer_id);
            if ($customer !== null) {
                $discount = Schema::num('customers', 'discount', $customer['discount']);
                $discount_type = (int) $customer['discount_type'];
            }
        }
        // #99: an item the customer's special code does not cover is sold as to anyone else (the shop's default discount)
        $code = $this->special_code();
        $plain = fn (string $key): bool => $code !== '' && !$this->item_covered($key, $code);
        $mode = $this->get_mode();
        $quantity = Num::int($mode === 'return' ? -1 : 1);
        $location = $this->location;

        if ($mode === 'return' && $this->is_valid_receipt($item)) {
            $this->return_entire_sale($item);
        } elseif ($this->is_valid_item_kit($item)) {
            $pieces = explode(' ', $item);
            $kit_id = count($pieces) > 1 ? $pieces[1] : $item;
            $kit = $this->store->kit($kit_id) ?? ['kit_item_id' => null, 'price_option' => null, 'print_option' => null, 'kit_discount' => Num::zero(), 'kit_discount_type' => null];
            $price_option = $kit['price_option'] === null ? null : (int) $kit['price_option'];
            $print_option = $kit['print_option'] === null ? null : (int) $kit['print_option'];
            $with_kit = static function (Num $discount, int $discount_type) use ($kit): array {
                if ($discount_type === (int) $kit['kit_discount_type']) {
                    if ($kit['kit_discount']->gt($discount)) {
                        $discount = $kit['kit_discount'];
                    }
                } else {
                    $discount = $kit['kit_discount'];
                    $discount_type = (int) $kit['kit_discount_type'];
                }

                return [$discount, $discount_type];
            };
            [$discount, $discount_type] = $with_kit($discount, $discount_type);
            // the parts the special code does not cover share the default discount's own track (#99)
            [$plain_discount, $plain_type] = $code !== '' ? $with_kit($default_discount, $default_type) : [$discount, $discount_type];
            if (!empty($kit['kit_item_id'])) {
                $added = $plain((string) $kit['kit_item_id'])
                    ? $this->cart->add_item((string) $kit['kit_item_id'], $quantity, $location, $plain_discount, $plain_type, Cart::PRICE_MODE_KIT, $price_option, $print_option)
                    : $this->cart->add_item((string) $kit['kit_item_id'], $quantity, $location, $discount, $discount_type, Cart::PRICE_MODE_KIT, $price_option, $print_option);
                if (!$added) {
                    $data['error'] = ['key' => 'sales_unable_to_add_item'];
                } else {
                    $data['warning'] = $this->out_of_stock($kit_id, $location);
                }
            }
            // a kit's components share what is left of a fixed kit discount
            $stock_warning = null;
            $result = true;
            $component_discount = $discount;
            $plain_component = $plain_discount;
            foreach ($this->store->kit_items($kit_id) as $component) {
                $result = ($plain((string) $component['item_id'])
                    ? $this->cart->add_item((string) $component['item_id'], $component['quantity'], $location, $plain_component, $plain_type, Cart::PRICE_MODE_KIT, $price_option, $print_option)
                    : $this->cart->add_item((string) $component['item_id'], $component['quantity'], $location, $component_discount, $discount_type, Cart::PRICE_MODE_KIT, $price_option, $print_option)) && $result;
                if ($stock_warning === null || $stock_warning === '') {
                    $stock_warning = $this->out_of_stock((string) $component['item_id'], $location);
                }
            }
            if (!$result) {
                $data['error'] = ['key' => 'sales_unable_to_add_item'];
            } elseif ($stock_warning !== null && $stock_warning !== '') {
                $data['warning'] = $stock_warning;
            }
        } else {
            if ($plain($item)) {
                $discount = $default_discount;
                $discount_type = $default_type;
            }
            if (!$this->cart->add_item($item, $quantity, $location, $discount, $discount_type)) {
                $data['error'] = ['key' => 'sales_unable_to_add_item'];
            } else {
                $data['warning'] = $this->out_of_stock($item, $location);
            }
        }

        return $this->reload($data);
    }

    /**
     * Sales::edit_item(): $post is what the line form sends (price, quantity, discount as shown, discount_type only
     * when the cashier flips it, description, serialnumber, location, discounted_total for amount entry items)
     */
    public function edit_item(int $line, array $post): array
    {
        $this->boot();
        $data = [];
        $price = $this->display->parse($post['price'] ?? null);
        $quantity = $this->display->parse($post['quantity'] ?? null);
        $discount_type = array_key_exists('discount_type', $post) && $post['discount_type'] !== null ? (int) $post['discount_type'] : null;
        $discount = $this->display->parse($post['discount'] ?? null);
        $location = (int) ($post['location'] ?? $this->location);
        $discounted_total = isset($post['discounted_total']) && $post['discounted_total'] !== '' ? Num::of((string) $post['discounted_total']) : null;

        $valid = true;
        foreach (['price' => $price, 'quantity' => $quantity, 'discount' => $discount] as $field => $value) {
            if (trim((string) ($post[$field] ?? '')) === '' || $value === null) {
                $valid = false;
            }
        }
        if ($valid && !$this->discount_in_range($line, $price, $discount, $discount_type)) {
            $valid = false;
        }
        if ($valid) {
            $this->cart->edit_item($line, (string) ($post['description'] ?? ''), (string) ($post['serialnumber'] ?? ''), $quantity, $discount, $discount_type, $price, $discounted_total);
            $this->payments->clear();
        } else {
            $data['error'] = ['key' => 'sales_error_editing_item'];
        }
        $item_id = isset($this->cart->lines[$line]) ? (string) $this->cart->lines[$line]->item_id : '-1';
        $data['warning'] = $this->out_of_stock($item_id, $location);

        return $this->reload($data);
    }

    /**
     * A line's price and discount as the register takes them (Aikido: discount bounds): the price and the discount are
     * never below zero and a percent discount is at most 100. A fixed one above the price is taken and counts as the
     * price (Cart::item_discount caps every line's discount at the line), so a line with the shop's default discount
     * still takes a new quantity.
     */
    private function discount_in_range(int $line, Num $price, Num $discount, ?int $discount_type): bool
    {
        $type = $discount_type ?? ($this->cart->lines[$line]->discount_type ?? Line::PERCENT);
        if (!in_array($type, [Line::PERCENT, Line::FIXED], true) || $price->sign() < 0 || $discount->sign() < 0) {
            return false;
        }

        return $type !== Line::PERCENT || !$discount->gt(Num::int(100));
    }

    public function delete_item(int $line): array
    {
        $this->boot();
        $this->cart->delete_item($line);
        $this->payments->clear();

        return $this->reload();
    }

    public function remove_customer(): array
    {
        $this->boot();
        $this->forget_customer_payments();
        $this->invoice_number = null;
        $this->quote_number = null;
        $this->customer_id = -1;
        $this->forget_buyer();
        $this->forget_rung();

        return $this->reload();
    }

    /** Another customer: the lines brought back from a saved sale no longer keep that sale's coverage (#99) */
    /**
     * Another customer, or none: the points paid and the gift cards bound to the customer before are not this one's
     * (Aikido: customer-bound tender kept after a customer change); a card anyone may use stays
     */
    private function forget_customer_payments(): void
    {
        $this->giftcard_remainder = null;
        $this->rewards_remainder = null;
        $this->payments->delete(Payment::REWARDS);
        foreach (array_keys($this->payments->copy()) as $type) {
            if (str_starts_with($type, Payment::GIFT_CARD . ':')) {
                $card = $this->store->giftcard(substr($type, strlen(Payment::GIFT_CARD) + 1));
                if ($card === null || $card['person_id'] !== null) {
                    $this->payments->delete($type);
                }
            }
        }
    }

    private function forget_rung(): void
    {
        foreach ($this->cart->lines as $line) {
            $line->special_covered = null;
        }
    }

    /**
     * What the cashier typed in the customer panel's buyer fields (id_number, name, tin, child_name, child_birth_date;
     * a field not sent stays as it was). Nothing is shown again (the fields are the page's own). A value longer than
     * its field, or a birth date that is not a date, is not taken (the field's own limits stop a cashier).
     */
    public function set_buyer(array $typed): ?array
    {
        foreach (['id_number' => ['buyer_id', DiscountBuyer::ID_MAX], 'name' => ['buyer_name', DiscountBuyer::NAME_MAX], 'tin' => ['buyer_tin', DiscountBuyer::TIN_MAX],
            'child_name' => ['buyer_child', DiscountBuyer::NAME_MAX]] as $key => [$field, $max]) {
            if (array_key_exists($key, $typed) && ($text = DiscountBuyer::text($typed[$key], $max)) !== null) {
                $this->$field = $text;
            }
        }
        if (array_key_exists('child_birth_date', $typed) && ($date = DiscountBuyer::date($typed['child_birth_date'])) !== null) {
            $this->buyer_child_birth = $date;
        }

        return null;
    }

    /**
     * The special-discount buyer of the sale on the register (null: no customer, or one without a discount code):
     * code, id_label (BIR's name for the ID), id_number, name, tin, child_name, child_birth_date (Solo Parent only),
     * required (completing it needs the ID number: a sale or an invoice, not a return, quote or work order). What the
     * cashier did not type is the customer's own: the ID number remembered from the customer's last sale with the same
     * code, the customer's name and Tax Id.
     */
    public function buyer(): ?array
    {
        if ($this->customer_id === -1) {
            return null;
        }
        $customer = $this->store->customer($this->customer_id);
        $code = DiscountBuyer::code($this->buyer_code ?? ($customer['discount_code'] ?? null));
        if ($customer === null || $code === '') {
            return null;
        }
        $remembered = $this->store->remembered_buyer_id($this->customer_id);
        $name = trim($customer['first_name'] . ' ' . $customer['last_name']);
        $typed_name = $this->buyer_name ?? '';

        return [
            'code' => $code,
            'id_label' => DiscountBuyer::id_label($code),
            'id_number' => $this->buyer_id ?? ($remembered !== null && $remembered['code'] === $code ? (string) $remembered['id_number'] : ''),
            // a name emptied by mistake is the customer's (the books need one)
            'name' => $typed_name !== '' ? $typed_name : $name,
            'tin' => $this->buyer_tin ?? trim((string) ($customer['tax_id'] ?? '')),
            'child_name' => $code === 'SP' ? ($this->buyer_child ?? '') : '',
            'child_birth_date' => $code === 'SP' ? ($this->buyer_child_birth ?? '') : '',
            'required' => !in_array($this->get_mode(), ['return', 'sale_quote', 'sale_work_order'], true),
        ];
    }

    /** The buyer fields typed for another customer (or another sale) are not this one's */
    private function forget_buyer(): void
    {
        $this->buyer_code = null;
        $this->buyer_id = null;
        $this->buyer_name = null;
        $this->buyer_tin = null;
        $this->buyer_child = null;
        $this->buyer_child_birth = null;
    }

    /** A saved sale's buyer record brought back with the sale (its code stays the sale's) */
    private function load_buyer(int $sale_id): void
    {
        $this->forget_buyer();
        $record = $this->store->discount_buyer($sale_id);
        if ($record === null) {
            return;
        }
        $this->buyer_code = (string) $record['code'];
        $this->buyer_id = (string) $record['id_number'];
        $this->buyer_name = (string) $record['name'];
        $this->buyer_tin = (string) $record['tin'];
        $this->buyer_child = (string) $record['child_name'];
        $this->buyer_child_birth = (string) $record['child_birth_date'];
    }

    /** Sales::add_payment(): $amount is what was typed ("Gift Card": the card number) */
    public function add_payment(string $payment_type, string $amount): array
    {
        $this->boot();
        $data = [];
        $typed = trim($amount);
        if ($payment_type !== Payment::GIFT_CARD) {
            $parsed = $typed === '' ? null : $this->display->parse($typed);
            if ($parsed === null) {
                $data['error'] = ['key' => 'sales_must_enter_numeric'];

                return $this->reload($data);
            }
            // never finer than the shop's money (Aikido: 99.6 in a whole-peso shop is "covered" within half a peso)
            if (!$parsed->round($this->shop->currency_decimals, Num::HALF_UP)->eq($parsed)) {
                $data['error'] = ['key' => 'rpos_sales_tender_decimals', 'args' => [(string) $this->shop->currency_decimals]];

                return $this->reload($data);
            }
        } elseif ($typed === '') {
            $data['error'] = ['key' => 'sales_must_enter_numeric_giftcard'];

            return $this->reload($data);
        }
        if (!in_array($payment_type, [Payment::GIFT_CARD, Payment::REWARDS, Payment::WITHHOLDING], true) && !$this->tender_in_range($payment_type, $parsed)) {
            $data['error'] = ['key' => $this->buyer_is_owed() ? 'rpos_sales_refund_over' : 'rpos_sales_tender_over', 'args' => [$this->display->currency($this->exact_due()->abs())]];

            return $this->reload($data);
        }

        if (in_array($payment_type, [Payment::GIFT_CARD, Payment::REWARDS], true) && !$this->stored_value_fits()) {
            // Aikido: a gift card or points pay what is due, or take back a refund of goods; never an overpayment's excess
            $data['error'] = ['key' => 'rpos_sales_tender_over', 'args' => [$this->display->currency($this->exact_due()->sign() > 0 ? $this->exact_due() : Num::zero())]];

            return $this->reload($data);
        }

        if ($payment_type === Payment::GIFT_CARD) {
            $number = $typed;
            $type = $payment_type . ':' . $number;
            $current = $this->payments->get($type)?->payment_amount ?? Num::zero();
            $card = $this->store->giftcard($number);
            $value = $card === null ? Num::zero() : Schema::num('giftcards', 'value', $card['value']);
            // an unknown card has customer 0, so it is refused for any customer (behaviour 19)
            $card_customer = $card === null ? 0 : $card['person_id'];
            if ($card_customer !== null && (string) $card_customer !== (string) $this->get_customer()) {
                $data['error'] = ['key' => 'giftcards_cannot_use', 'args' => [$number]];
            } elseif ($value->sub($current)->cmp(0) <= 0 && $this->get_mode() === 'sale') {
                $data['error'] = ['key' => 'giftcards_remaining_balance', 'args' => [$number, $this->display->currency($value)]];
            } else {
                $remaining = $value->sub($this->amount_due());
                if ($remaining->sign() < 0) {
                    $remaining = Num::zero();
                }
                $this->giftcard_remainder = $remaining;
                $data['warning'] = ['key' => 'giftcards_remaining_balance', 'args' => [$number, $this->display->currency($remaining)]];
                $due = $this->amount_due();
                // min(due, card value): the due is bcmath text (0.0 when nothing is due), the value as stored
                $this->payments->add($type, $due->cmp($value) <= 0 ? $due : $value, 0, $due->cmp($value) > 0 || !$due->is_zero());
            }
        } elseif ($payment_type === Payment::REWARDS) {
            $customer = $this->active_customer($this->get_customer());
            if ($customer !== null && !empty($customer['package_id'])) {
                $points = $customer['points'] === null ? Num::zero() : Num::int((int) $customer['points']);
                $current = $this->payments->get($payment_type)?->payment_amount ?? Num::zero();
                if ($points->sub($current)->cmp(0) <= 0) {
                    $data['error'] = ['key' => 'rewards_remaining_balance', 'suffix' => $this->display->currency($points)];
                } else {
                    $remaining = $points->sub($this->amount_due());
                    if ($remaining->sign() < 0) {
                        $remaining = Num::zero();
                    }
                    $this->rewards_remainder = $remaining;
                    $data['warning'] = ['key' => 'rewards_remaining_balance', 'suffix' => $this->display->currency($remaining)];
                    $due = $this->amount_due();
                    $this->payments->add($payment_type, $due->cmp($points) <= 0 ? $due : $points, 0, $due->cmp($points) <= 0 && !$due->is_zero());
                }
            }
        } elseif ($payment_type === Payment::WITHHOLDING) {
            // a buyer withholds part of what it owes, never more (it would come back as change) and never nothing
            $due = $this->amount_due();
            if (!$parsed->gt(0) || $parsed->gt($due)) {
                $data['error'] = ['key' => 'rpos_sales_withholding_over', 'args' => [$this->display->currency($due->sign() > 0 ? $due : Num::zero())]];
            } else {
                $this->payments->add($payment_type, $parsed);
            }
        } elseif ($payment_type === Payment::CASH) {
            $rounded_total = $this->get_total();
            $sales_total = $this->get_total(false);
            $this->payments->add($payment_type, $parsed);
            $adjustment = $rounded_total->sub($sales_total);
            if (!$adjustment->is_zero()) {
                $this->payments->cash_mode = 1;
                $this->payments->add(Payment::CASH_ADJUSTMENT, $adjustment, 1);
            }
        } else {
            $this->payments->add($payment_type, $parsed);
        }

        return $this->reload($data);
    }

    /**
     * What is still owed to the shop to the centavo (below zero: owed to the buyer), the sale's total without cash
     * rounding less what is paid: what a non-cash payment may cover exactly
     */
    private function exact_due(): Num
    {
        return Num::bc_sub($this->get_total(false), $this->payments->total(), $this->shop->scale);
    }

    /**
     * Whether a typed tender fits the sale (Aikido: negative tenders, refunds over the goods, non-cash change; the
     * owner's decision of 2026-12-11 over tests/golden/README #2, #3). While the shop is owed, a payment is above 0 and
     * only cash may be more than is due (its change); while the buyer is owed (a return, or a sale of returned goods),
     * the refund is typed below 0 and never more than they are owed (cash: as cash-rounded).
     */
    private function tender_in_range(string $payment_type, Num $amount): bool
    {
        $exact = $this->exact_due();
        $is_cash = $payment_type === Payment::CASH;
        if ($this->buyer_is_owed()) {
            $limit = $exact->sign() < 0 ? $exact->abs() : Num::zero();
            if ($is_cash) {
                $rounded = $this->totals->cash_round($limit);
                $limit = $rounded->gt($limit) ? $rounded : $limit;
            }

            return $amount->sign() <= 0 && !$amount->abs()->gt($limit);
        }
        if ($amount->sign() < 0) {
            return false;
        }

        return $is_cash || !$amount->gt($exact->sign() > 0 ? $exact : Num::zero());
    }

    /**
     * Whether a gift card or points may be paid now: something is due, or the goods themselves are coming back (a
     * refund onto the card or the points); never the excess of a cash overpayment, which is change
     */
    private function stored_value_fits(): bool
    {
        $due = $this->amount_due();

        return $due->sign() > 0 || ($due->sign() < 0 && $this->get_total(false)->sign() < 0);
    }

    /** Whether the sale owes the buyer (a return's refund), by what is left to pay or, with nothing left, by its mode */
    private function buyer_is_owed(): bool
    {
        $exact = $this->exact_due();

        return $exact->sign() < 0 || ($exact->sign() === 0 && $this->get_mode() === 'return');
    }

    public function delete_payment(string $payment_id): array
    {
        $this->boot();
        $this->payments->delete(urldecode($payment_id));

        return $this->reload();
    }

    /**
     * Sales::complete(): saves the sale (or the quote / work order / invoice) and returns the receipt; null when
     * the sale could not be saved (the cart is kept, behaviour 2 / zero_large-0009)
     */
    public function complete(): ?array
    {
        $this->boot();
        // Aikido: what the cart took while a feature was on is not completed after the admin switched it off
        $off = $this->drop_switched_off();
        if ($off !== null) {
            return $this->reload(['error' => ['key' => 'rpos_sales_feature_off', 'args' => [$off]]]);
        }
        foreach ($this->cart->lines as $line) {
            if ($this->sell_from !== null && !in_array($line->item_location, $this->sell_from, true)) {
                return $this->reload(['error' => ['key' => 'rpos_sales_line_branch', 'args' => []]]);
            }
        }
        $vat_exempt = $this->sync_vat_exemption();
        $buyer = $this->buyer();
        if ($buyer !== null && $buyer['required'] && $buyer['id_number'] === '') {
            // the discount is given only on seeing the ID (BIR disallows it without the ID number: RR 7-2010, RR 5-2017,
            // RR 13-2020, RR 1-2023)
            return $this->reload(['error' => ['key' => 'rpos_sales_buyer_id_required', 'args' => [$buyer['id_label']]]]);
        }
        // the free plan's 500 sales a month (core/Plan, owner 2026-12-07): a sale that would be the 501st saves nothing and says
        // so plainly (the cart stays); a return, a quote and a work order take no slot, and a paid shop is never asked
        if (\Radiance\Plan::free() && $this->store instanceof SqliteStore && !in_array($this->get_mode(), ['return', 'sale_quote', 'sale_work_order'], true) && !\Radiance\Plan::room($this->store->db(), 'sales_month')) {
            \Radiance\Lang::load('rpos_plan'); // the words are in rpos_plan, not loaded with the register's
            return $this->reload(['error' => ['key' => 'rpos_plan_limit_sales_month', 'args' => []]]);
        }
        // #350: a return (Return mode, or a minus line in a sale or invoice) completes only with its reason and its original
        // receipt, checked against that receipt here, inside the sale's write lock; anything missing or not matching saves
        // nothing and says what to fix (the cart stays)
        $return = null;
        if ($this->return_rules && Returns::is_return($this->get_mode(), $this->cart->lines)) {
            $checked = Returns::check($this->store, $this->return_receipt, $this->return_code, $this->return_text, $this->cart->lines, $this->shop->on('invoice_enable'));
            if ($checked['error'] !== null) {
                return $this->reload(['error' => ['key' => $checked['error']['key'], 'args' => $checked['error']['args']], 'return_error' => $checked['error']['field']]);
            }
            $return = $checked['link'] + ['source' => Returns::REGISTER];
        }
        $sale_id = $this->sale_id;
        $data = ['vat_exempt' => $vat_exempt];
        $customer_id = $this->get_customer();
        $invoice_number = $this->invoice_number;
        $work_order_number = $this->work_order_number;
        $quote_number = $this->quote_number;
        $data['invoice_number'] = $invoice_number;
        $data['work_order_number'] = $work_order_number;
        $data['quote_number'] = $quote_number;
        $data['cur_giftcard_value'] = $this->giftcard_remainder;
        $data['cur_rewards_value'] = $this->rewards_remainder;
        $data['price_work_orders'] = $this->is_price_work_orders();
        $customer = $this->customer_data($customer_id, $data, false);

        $lines = $this->cart->lines;
        $taxes = $this->cart_taxes();
        $data['taxes'] = $taxes['taxes'];
        $data['flags'] = $taxes['flags'];
        $data['discount'] = $this->cart->discount();
        $data['discount_code'] = $customer === null ? '' : (string) ($customer['discount_code'] ?? '');
        $payments = $this->payments->copy();

        $totals = $this->get_totals($taxes['taxes']);
        $data += $this->totals_data($totals);
        $data['total'] = $totals['total'];
        $data['cash_rounding'] = $this->payments->cash_rounding;
        $data['cash_mode'] = $this->payments->cash_mode;
        $data['amount_due'] = $this->payments->cash_mode ? $totals['cash_amount_due'] : $totals['amount_due'];
        $data['amount_change'] = $data['amount_due']->neg();

        if ($data['amount_change']->gt(0)) {
            if (isset($payments[Payment::CASH])) {
                $payments[Payment::CASH]->cash_refund = $data['amount_change'];
            } else {
                $payments[Payment::CASH] = new Payment(Payment::CASH, Num::zero(), $data['amount_change'], 0);
            }
        }
        $data['payments'] = $payments;
        $data['print_price_info'] = true;
        $saver = new SaveRows($this->shop, $this->store, $this->now->format('Y-m-d H:i:s'));
        $saver->machine = $this->machine;
        // the return document names the receipt it returns (#86): the one checked (#350), else the one scanned
        $this->machine?->returning($this->get_mode() === 'return' ? ($return['of'] ?? $this->return_of) : null);
        $saver->return = $return;
        // kept only when the sale is completed (a quote or work order keeps none); a return without an ID keeps none
        $saver->buyer = $buyer !== null && $buyer['id_number'] !== '' ? $buyer : null;
        $saver->coverage = $this->coverage_record();
        $numbering = new Numbering($this->store, $this->now);
        $item_taxes = [$taxes['taxes'], $taxes['item_taxes']];

        if ($this->get_mode() === 'sale_invoice' && $this->shop->on('invoice_enable')) {
            $format = $this->shop->get('sales_invoice_format');
            if ($format !== '' && ($invoice_number === null || $invoice_number === '')) {
                $invoice_number = $numbering->render($format, $customer);
            }
            if ($sale_id === -1 && $this->number_exists('invoice_number', $invoice_number)) {
                $data['error'] = ['key' => 'sales_invoice_number_duplicate', 'args' => [(string) $invoice_number]];

                return $this->reload($data);
            }
            $data['invoice_number'] = $invoice_number;
            $data['sale_status'] = SaveRows::COMPLETED;
            $id = $saver->save($sale_id, SaveRows::COMPLETED, $lines, $customer_id, $this->person_id, $this->comment, $invoice_number, $work_order_number, $quote_number, SaveRows::SALE_TYPE_INVOICE, $payments, $item_taxes);
            $data['sale_id_num'] = $id;
            $data['sale_id'] = 'POS ' . $id;
            if ($id === -1) {
                return null;
            }
            $page = $this->document_page('sales/' . $this->shop->get('invoice_type', 'invoice'), $data);
            $this->clear_all();

            return $page;
        }
        if ($this->get_mode() === 'sale_work_order') {
            if (!$this->is_price_work_orders()) {
                $data['print_price_info'] = false;
            }
            if ($work_order_number === null || $work_order_number === '') {
                $work_order_number = $numbering->render($this->shop->get('work_order_format'), $customer);
            }
            // the work order number check looks in invoice_number (README: never finds a duplicate)
            if ($sale_id === -1 && $this->number_exists('invoice_number', $work_order_number)) {
                $data['error'] = ['key' => 'sales_work_order_number_duplicate'];

                return $this->reload($data);
            }
            $data['work_order_number'] = $work_order_number;
            $data['sale_status'] = SaveRows::SUSPENDED;
            $id = $saver->save($sale_id, SaveRows::SUSPENDED, $lines, $customer_id, $this->person_id, $this->comment, $invoice_number, $work_order_number, $quote_number, SaveRows::SALE_TYPE_WORK_ORDER, $payments, $item_taxes);
            $data['sale_id_num'] = $id;
            $this->suspended_id = $id;
            $page = $this->document_page('sales/work_order', $data);
            $this->clear_all();

            return $page;
        }
        if ($this->get_mode() === 'sale_quote') {
            if ($quote_number === null || $quote_number === '') {
                $quote_number = $numbering->render($this->shop->get('sales_quote_format'), $customer);
            }
            if ($sale_id === -1 && $this->number_exists('quote_number', $quote_number)) {
                $data['error'] = ['key' => 'sales_quote_number_duplicate'];

                return $this->reload($data);
            }
            $data['quote_number'] = $quote_number;
            $data['sale_status'] = SaveRows::SUSPENDED;
            $id = $saver->save($sale_id, SaveRows::SUSPENDED, $lines, $customer_id, $this->person_id, $this->comment, $invoice_number, $work_order_number, $quote_number, SaveRows::SALE_TYPE_QUOTE, $payments, $item_taxes);
            $data['sale_id_num'] = $id;
            $this->suspended_id = $id;
            $page = $this->document_page('sales/quote', $data);
            $this->clear_all();

            return $page;
        }

        $data['sale_status'] = SaveRows::COMPLETED;
        $sale_type = $this->get_mode() === 'return' ? SaveRows::SALE_TYPE_RETURN : SaveRows::SALE_TYPE_POS;
        $id = $saver->save($sale_id, SaveRows::COMPLETED, $lines, $customer_id, $this->person_id, $this->comment, $invoice_number, $work_order_number, $quote_number, $sale_type, $payments, $item_taxes);
        $data['sale_id_num'] = $id;
        $data['sale_id'] = 'POS ' . $id;
        if ($id === -1) {
            return null;
        }
        $page = $this->document_page('sales/receipt', $data);
        $this->clear_all();

        return $page;
    }

    /** Sales::suspend(): saved with its payments (cards and points charged) but no taxes and no stock change */
    public function suspend(): array
    {
        $this->boot();
        $this->sync_vat_exemption();
        $saver = new SaveRows($this->shop, $this->store, $this->now->format('Y-m-d H:i:s'));
        $saver->coverage = $this->coverage_record();
        $id = $saver->save($this->sale_id, SaveRows::SUSPENDED, $this->cart->lines, $this->get_customer(), $this->person_id, $this->comment, $this->invoice_number, $this->work_order_number, $this->quote_number, $this->sale_type ?? SaveRows::SALE_TYPE_POS, $this->payments->list, [[], []]);
        $data = $id === -1 ? ['error' => ['key' => 'sales_unsuccessfully_suspended_sale']] : ['success' => ['key' => 'sales_successfully_suspended_sale']];
        $this->clear_all();

        return $this->reload($data);
    }

    /** Sales::unsuspend(): the saved sale back in the cart, in the register mode of its type */
    public function unsuspend(int $sale_id): array
    {
        $this->boot();
        $this->clear_all();
        if ($sale_id > 0) {
            $this->copy_entire_sale($sale_id);
        }
        $this->mode = match ($this->sale_type) {
            SaveRows::SALE_TYPE_QUOTE => 'sale_quote',
            SaveRows::SALE_TYPE_WORK_ORDER => 'sale_work_order',
            SaveRows::SALE_TYPE_INVOICE => 'sale_invoice',
            SaveRows::SALE_TYPE_RETURN => 'return',
            default => 'sale',
        };

        return $this->reload();
    }

    /**
     * Gift Card payments while the admin has Gift Cards off, a quote or a work order while Invoices are off: taken off
     * the sale (a plain sale again, its payments to take again)
     * @return string|null what was taken off, else null
     */
    private function drop_switched_off(): ?string
    {
        $off = null;
        if (!\Radiance\Features::on('giftcards')) {
            foreach (array_keys($this->payments->copy()) as $type) {
                if (str_starts_with($type, Payment::GIFT_CARD . ':')) {
                    $this->payments->delete($type);
                    $this->giftcard_remainder = null;
                    $off = Payment::GIFT_CARD;
                }
            }
        }
        if (in_array($this->get_mode(), ['sale_quote', 'sale_work_order'], true) && !\Radiance\Features::on('invoices')) {
            $off ??= $this->get_mode() === 'sale_quote' ? 'Quote' : 'Work Order';
            $this->mode = 'sale';
            $this->sale_type = SaveRows::SALE_TYPE_POS;
            $this->payments->clear();
        }

        return $off;
    }

    /** Sales::cancel(): a resumed suspended sale is canceled (a work order keeps its row as canceled) */
    public function cancel(): array
    {
        $this->boot();
        if ($this->sale_id !== -1) {
            // Aikido: only a sale still suspended; one completed since is voided from the sales list (sales_delete)
            (new SaveRows($this->shop, $this->store, $this->now->format('Y-m-d H:i:s')))
                ->cancel_suspended($this->sale_id, $this->person_id, $this->sale_type === SaveRows::SALE_TYPE_WORK_ORDER);
            $this->sale_id = -1;
        }
        $this->clear_all();

        return $this->reload();
    }

    /** Sales::delete(): the sales list's delete (the sale becomes canceled, a completed one gives its stock back) */
    public function delete_sale(int $sale_id): ?array
    {
        $this->boot();
        (new SaveRows($this->shop, $this->store, $this->now->format('Y-m-d H:i:s')))->delete_sale($sale_id, $this->person_id, true);

        return null;
    }

    /** Sales::receipt(): the receipt printed again from the saved rows (the register's own cart is untouched) */
    public function receipt(int $sale_id): array
    {
        $copy = new self($this->store, $this->person_id, $this->now);

        return $copy->load_sale_data($sale_id);
    }

    /** The sales list row of a saved sale (Takings) */
    public function takings(int $sale_id): ?array
    {
        return (new Takings($this->shop, $this->store))->sale($sale_id);
    }

    // =====================================================================================================
    // the sale between requests, payments, totals
    // =====================================================================================================

    public function get_mode(): string
    {
        $this->mode ??= 'sale';

        return $this->mode;
    }

    public function get_customer(): int
    {
        return $this->customer_id;
    }

    private function is_price_work_orders(): bool
    {
        return $this->price_work_orders === 'true' || $this->price_work_orders === '1';
    }

    /** The sale's total on the cart as it is now */
    private function get_total(bool $include_cash_rounding = true): Num
    {
        return $this->totals->sale_total($this->cart, $this->cart_taxes()['taxes'], $this->payments->cash_mode, $include_cash_rounding);
    }

    /** What is left to pay */
    private function amount_due(): Num
    {
        return $this->totals->amount_due($this->cart, $this->cart_taxes()['taxes'], $this->payments);
    }

    /** Every total the page, the receipt and the save use */
    private function get_totals(array $taxes): array
    {
        return $this->totals->totals($this->cart, $taxes, $this->payments, $this->get_mode());
    }

    private function totals_data(array $totals): array
    {
        return [
            'subtotal' => $totals['subtotal'],
            'payments_total' => $totals['payment_total'],
            'payments_cover_total' => $totals['payments_cover_total'],
            'prediscount_subtotal' => $totals['prediscount_subtotal'],
            'cash_total' => $totals['cash_total'],
            'non_cash_total' => $totals['total'],
            'cash_amount_due' => $totals['cash_amount_due'],
            'non_cash_amount_due' => $totals['amount_due'],
        ];
    }

    private function cart_taxes(?int $sale_id = null): array
    {
        $customer = $this->customer_id === -1 ? null : ($this->store->customer($this->customer_id) ?? ['taxable' => 0]);
        $exempt = $this->is_vat_exempt_sale();

        // an exempt sale's lines its code does not cover keep their VAT (#99)
        return $this->tax->cart_taxes($this->cart->lines, $customer, $this->get_mode(), $exempt, $sale_id, $exempt ? $this->exempt_lines() : null);
    }

    // ---- which lines the special discount covers (#99, Coverage) ----

    /**
     * The sale's special-discount code (SC, PWD, NAAC, SP; '' none): a saved sale's own when it came back with one (a
     * return by receipt, a resumed sale), else the customer's, as buyer() names it
     */
    private function special_code(): string
    {
        if ($this->customer_id === -1) {
            return '';
        }
        if ($this->code_memo === null || $this->code_memo[0] !== $this->customer_id || $this->code_memo[1] !== $this->buyer_code) {
            $customer = $this->store->customer($this->customer_id);
            $code = $customer === null ? '' : DiscountBuyer::code($this->buyer_code ?? ($customer['discount_code'] ?? null));
            $this->code_memo = [$this->customer_id, $this->buyer_code, $code];
        }

        return $this->code_memo[2];
    }

    /** Store::discount_coverage() for this request */
    private function coverage(int $item_id, string $code): array
    {
        return $this->coverage_cache[$item_id . '|' . $code] ??= $this->store->discount_coverage($item_id, $code);
    }

    /** Whether the sale's special discount covers $line (always, in a sale without a code) */
    private function covered(Line $line): bool
    {
        $code = $this->special_code();
        if ($code === '') {
            return true;
        }

        return $line->special_covered ?? $this->coverage($line->item_id, $code)['covered'];
    }

    /** Whether $code covers the item a cashier rings ($key: its id or number; unknown: true, nothing is added) */
    private function item_covered(string $key, string $code): bool
    {
        $item = $this->store->find_item($key, false);

        return $item === null || $this->coverage((int) $item['item_id'], $code)['covered'];
    }

    /** In a VAT-exempt sale: the lines (cart keys) its code covers, which lose their VAT; null when it covers them all */
    private function exempt_lines(): ?array
    {
        $keys = [];
        $all = true;
        foreach ($this->cart->lines as $key => $line) {
            if ($this->covered($line)) {
                $keys[] = $key;
            } else {
                $all = false;
            }
        }

        return $all ? null : $keys;
    }

    /**
     * What a saved sale keeps of how its items were rung (SaveRows::coverage, rpos_sale_coverage): item_id => code,
     * covered, vat_exempt; nothing when every line is covered (as every sale before #99) or the sale has no code
     */
    private function coverage_record(): array
    {
        $code = $this->special_code();
        if ($code === '') {
            return [];
        }
        $exempt = $this->is_vat_exempt_sale();
        $rows = [];
        $all = true;
        foreach ($this->cart->lines as $line) {
            $covered = $this->covered($line);
            $all = $all && $covered;
            $rows[$line->item_id] = ['code' => $code, 'covered' => $covered, 'vat_exempt' => $exempt && $covered];
        }

        return $all ? [] : $rows;
    }

    /**
     * What the page says of a line in a special-discount sale: the code, whether it covers the line, whether the line
     * lost its VAT, and why (Coverage::FROM_*: the item's own mark, its category's, the default, or as the saved sale
     * was rung), with the item's category
     */
    private function line_special(Line $line, string $code, bool $exempt): array
    {
        if ($line->special_covered !== null) {
            return ['code' => $code, 'covered' => $line->special_covered, 'vat_exempt' => $exempt && $line->special_covered, 'source' => Coverage::FROM_SALE, 'category' => ''];
        }
        $coverage = $this->coverage($line->item_id, $code);

        return ['code' => $code, 'covered' => $coverage['covered'], 'vat_exempt' => $exempt && $coverage['covered'], 'source' => $coverage['source'], 'category' => $coverage['category']];
    }

    /**
     * Whether the sale is VAT-exempt: the shop's SC/PWD setting and an SC, PWD or Solo Parent customer (NAAC keeps
     * its VAT: DiscountBuyer::VAT_EXEMPT)
     */
    private function is_vat_exempt_sale(): bool
    {
        if (!$this->shop->on('sc_pwd_vat_exempt') || $this->customer_id === -1) {
            return false;
        }
        $customer = $this->store->customer($this->customer_id);

        return DiscountBuyer::vat_exempt($customer['discount_code'] ?? null);
    }

    /**
     * While the sale is exempt each line is priced without the VAT inside it, in
     * centavos (112.00 -> 100.00), so the 20% comes off the VAT-free price; otherwise the prices come back. Only the
     * lines the sale's code covers lose their VAT (#99); the others keep their price.
     */
    private function sync_vat_exemption(): bool
    {
        $exempt = $this->is_vat_exempt_sale();
        $customer = $this->customer_id === -1 ? null : $this->store->customer($this->customer_id);
        foreach ($this->cart->lines as $line) {
            $changed = false;
            $line_exempt = $exempt && $this->covered($line);
            if ($line_exempt && !$line->vat_marked()) {
                $vat = $this->tax->included_tax_per_unit($line, $customer, $this->get_mode());
                if ($vat->gt(0) && $vat->lt($line->price)) {
                    $line->price_with_vat = $line->price;
                    $line->price = $this->totals->round_to_currency(Num::bc_sub($line->price, $vat, $this->shop->scale));
                    $changed = true;
                }
            } elseif (!$line_exempt && $line->vat_marked()) {
                if ($line->price_with_vat !== null) {
                    $line->price = $line->price_with_vat;
                }
                $line->price_with_vat = null;
                $line->vat_loaded = false;
                $changed = true;
            }
            if ($changed) {
                $this->cart->retotal($line);
            }
        }

        return $exempt;
    }

    /** A fresh sale: cart, payments, customer and numbers cleared */
    private function clear_all(): void
    {
        $this->sale_id = -1;
        $this->mode = null;
        $this->cart->lines = [];
        $this->comment = '';
        $this->invoice_number = null;
        $this->quote_number = null;
        $this->work_order_number = null;
        $this->sale_type = null;
        $this->giftcard_remainder = null;
        $this->payments->clear();
        $this->customer_id = -1;
        $this->return_of = null;
        $this->return_receipt = '';
        $this->return_code = '';
        $this->return_text = '';
        $this->payments->cash_rounding = null;
        $this->payments->cash_mode = null;
        $this->selected_payment_type = null;
        $this->forget_buyer();
    }

    /** A warning when the cart takes more than the stock, or goes below reorder level */
    private function out_of_stock(string $item_key, int $location): array|string
    {
        if ($item_key === '-1') {
            return '';
        }
        $item = $this->store->find_item($item_key, true);
        if ($item === null || (int) $item['stock_type'] !== Cart::HAS_STOCK) {
            return '';
        }
        // the stock and the cart are looked up with the text as typed (an item number finds no stock row)
        $id = ctype_digit($item_key) ? (int) $item_key : 0;
        $left = $this->store->stock($id, $location)->sub($this->cart->quantity_added($id, $location));
        if ($left->sign() < 0) {
            return ['key' => 'sales_quantity_less_than_zero'];
        }
        if ($left->lt(Schema::num('items', 'reorder_level', $item['reorder_level']))) {
            return ['key' => 'sales_quantity_less_than_reorder_level'];
        }

        return '';
    }

    /** A receipt number typed: "POS 12", or (invoices on) an invoice number */
    private function is_valid_receipt(string &$receipt): bool
    {
        if ($receipt === '') {
            return false;
        }
        $pieces = explode(' ', $receipt);
        if (count($pieces) === 2 && preg_match('/(POS)/i', $pieces[0])) {
            return ctype_digit($pieces[1]) && $this->store->rows('sales', ['sale_id' => (int) $pieces[1]]) !== [];
        }
        if ($this->shop->on('invoice_enable')) {
            $rows = $this->store->rows('sales', ['invoice_number' => $receipt]);
            if ($rows !== []) {
                $receipt = 'POS ' . $rows[0]['sale_id'];

                return true;
            }
        }

        return false;
    }

    /** Whether the text names a kit ("KIT 12" or a kit number); never while the admin has Item kits off (#326) */
    private function is_valid_item_kit(string $key): bool
    {
        if ($key === '' || $key === '0' || !\Radiance\Features::on('item_kits')) {
            return false;
        }
        $pieces = explode(' ', $key);
        if (count($pieces) === 2 && preg_match('/(KIT)/i', $pieces[0])) {
            return $this->store->kit_exists($pieces[1]);
        }
        if ($this->shop->on('allow_duplicate_barcodes')) {
            return false;
        }

        return $this->store->kit_number_exists($key);
    }

    private function number_exists(string $column, ?string $number): bool
    {
        return count($this->store->rows('sales', [$column => $number])) === 1;
    }

    /** The saved lines of a sale in the receipt order */
    private function sale_items_ordered(int $sale_id): array
    {
        $rows = $this->store->rows('sales_items', ['sale_id' => $sale_id]);
        $items = [];
        foreach ($rows as $i => $row) {
            $item = $this->store->item((int) $row['item_id']);
            if ($item === null) {
                continue;
            }
            $items[] = ['row' => $row, 'item' => $item, 'i' => $i];
        }
        $sequence = $this->shop->get('line_sequence');
        usort($items, function ($a, $b) use ($sequence) {
            if ($sequence === '0') {
                return $a['row']['line'] <=> $b['row']['line'];
            }
            if ($sequence === '1' || $sequence === '2') {
                $first = $sequence === '1'
                    ? $b['item']['stock_type'] <=> $a['item']['stock_type']
                    : strcasecmp((string) $a['item']['category'], (string) $b['item']['category']);

                return $first
                    ?: strcasecmp((string) $a['row']['description'], (string) $b['row']['description'])
                    ?: strcasecmp((string) $a['item']['name'], (string) $b['item']['name'])
                    ?: ($a['item']['qty_per_pack'] <=> $b['item']['qty_per_pack'])
                    ?: $a['i'] <=> $b['i'];
            }

            return $b['row']['line'] <=> $a['row']['line'];
        });

        return $items;
    }

    /** A whole sale returned: every line of the receipt, negative, with its customer */
    private function return_entire_sale(string $receipt): void
    {
        $sale_id = (int) explode(' ', $receipt)[1];
        $this->cart->lines = [];
        $this->customer_id = -1;
        $this->return_of = $sale_id;
        // #350: the receipt scanned is the return's original receipt
        $this->return_receipt = 'POS ' . $sale_id;
        foreach ($this->sale_items_ordered($sale_id) as $entry) {
            $row = $entry['row'];
            $discount = Schema::num('sales_items', 'discount', $row['discount']);
            $this->cart->add_item((string) $row['item_id'], Schema::num('sales_items', 'quantity_purchased', $row['quantity_purchased'])->neg(), (int) $row['item_location'], $discount, (int) $row['discount_type'], Cart::PRICE_MODE_STANDARD, null, null, Schema::num('sales_items', 'item_unit_price', $row['item_unit_price']), self::description($row['description']), self::description($row['serialnumber']), true);
        }
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0] ?? null;
        $this->customer_id = $sale !== null && $sale['customer_id'] !== null && $this->store->customer($sale['customer_id']) !== null ? (int) $sale['customer_id'] : -1;
        $this->mark_loaded_vat_exempt($sale_id);
        // the return names the buyer the sale was given to (the books list it under the sale's code)
        $this->load_buyer($sale_id);
    }

    /** A saved description / serial number as add_item() takes it ('' counts as none) */
    private static function description(?string $text): ?string
    {
        return $text === null || $text === '' ? null : $text;
    }

    /**
     * Lines of a saved exempt sale (no taxes stored) are already VAT-free. A sale
     * that kept how its items were rung (#99: a line its code did not cover) brings each line back as it was: covered
     * or not, VAT-free or not; a special sale that kept nothing had every line covered, so its lines stay covered
     * whatever the marks say now.
     */
    private function mark_loaded_vat_exempt(int $sale_id): void
    {
        $rung = $this->store->sale_coverage($sale_id);
        if ($rung !== []) {
            $exempt = $this->is_vat_exempt_sale();
            foreach ($this->cart->lines as $line) {
                $item = $rung[$line->item_id] ?? null;
                $line->special_covered = $item === null || $item['covered'];
                if ($exempt && $item !== null && $item['vat_exempt']) {
                    $line->vat_loaded = true;
                }
            }

            return;
        }
        $customer = $this->customer_id === -1 ? null : $this->store->customer($this->customer_id);
        if (DiscountBuyer::code($this->store->discount_buyer($sale_id)['code'] ?? ($customer['discount_code'] ?? null)) !== '') {
            foreach ($this->cart->lines as $line) {
                $line->special_covered = true;
            }
        }
        if (!$this->is_vat_exempt_sale() || $this->store->rows('sales_taxes', ['sale_id' => $sale_id]) !== []) {
            return;
        }
        foreach ($this->cart->lines as $line) {
            $line->vat_loaded = true;
        }
    }

    /** A saved sale back in the cart (resume, reprint) */
    private function copy_entire_sale(int $sale_id): void
    {
        $this->cart->lines = [];
        $this->customer_id = -1;
        foreach ($this->sale_items_ordered($sale_id) as $entry) {
            $row = $entry['row'];
            $discount = Schema::num('sales_items', 'discount', $row['discount']);
            $this->cart->add_item((string) $row['item_id'], Schema::num('sales_items', 'quantity_purchased', $row['quantity_purchased']), (int) $row['item_location'], $discount, (int) $row['discount_type'], Cart::PRICE_MODE_STANDARD, null, null, Schema::num('sales_items', 'item_unit_price', $row['item_unit_price']), self::description($row['description']), self::description($row['serialnumber']), true, (int) $row['print_option']);
        }
        $this->payments->cash_mode = 0;
        $stored = $this->store->rows('sales_payments', ['sale_id' => $sale_id]);
        usort($stored, fn ($a, $b) => strcasecmp((string) $a['payment_type'], (string) $b['payment_type']) ?: $a['payment_id'] <=> $b['payment_id']);
        if ($this->payments->cash_rounding) {
            $cash_only = true;
            foreach ($stored as $row) {
                if ($row['payment_type'] !== Payment::CASH && $row['payment_type'] !== Payment::CASH_ADJUSTMENT) {
                    $cash_only = false;
                }
            }
            $this->payments->cash_mode = $cash_only ? 1 : 0;
        }
        foreach ($stored as $row) {
            $this->payments->add((string) $row['payment_type'], Schema::num('sales_payments', 'payment_amount', $row['payment_amount']), (int) $row['cash_adjustment'], true);
        }
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0];
        $this->customer_id = $sale['customer_id'] !== null && $this->store->customer($sale['customer_id']) !== null ? (int) $sale['customer_id'] : -1;
        $this->mark_loaded_vat_exempt($sale_id);
        $this->employee = (int) $sale['employee_id'];
        $this->quote_number = $sale['quote_number'];
        $this->work_order_number = $sale['work_order_number'];
        $this->sale_type = (int) $sale['sale_type'];
        $this->comment = (string) ($sale['comment'] ?? '');
        $this->sale_id = $sale_id;
        $this->load_buyer($sale_id);
    }

    // =====================================================================================================
    // Pages
    // =====================================================================================================

    /** Sales::_reload(): the register */
    private function reload(array $data = []): array
    {
        $data['vat_exempt'] = $this->sync_vat_exemption();
        $data['cash_rounding'] = $this->payments->reset_cash_rounding();
        $customer = $this->customer_data($this->customer_id, $data, true);
        $data['mode'] = $this->get_mode();
        $data['tax_exclusive_subtotal'] = $this->cart->subtotal(true, true);
        $taxes = $this->cart_taxes();
        $data['taxes'] = $taxes['taxes'];
        $data['flags'] = $taxes['flags'];
        $data['discount'] = $this->cart->discount();
        $data['payments'] = $this->payments->copy();
        $totals = $this->get_totals($taxes['taxes']);
        $data['item_count'] = $totals['item_count'];
        $data['total_units'] = $totals['total_units'];
        $data = array_merge($data, $this->totals_data($totals));
        $data['subtotal'] = $totals['subtotal'];
        $data['payments_total'] = $totals['payment_total'];
        $data['payments_cover_total'] = $totals['payments_cover_total'];
        $data['cash_mode'] = $this->payments->cash_mode;
        $data['selected_payment_type'] = $this->selected_payment_type;
        if ($this->payments->cash_mode && ($this->selected_payment_type === Payment::CASH || $totals['payment_total']->gt(0))) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }
        $data['amount_change'] = $data['amount_due']->neg();
        $data['invoice_number'] = $this->invoice_number ?? $this->shop->get('sales_invoice_format');
        $data['price_work_orders'] = $this->is_price_work_orders();
        $data['pos_mode'] = $data['mode'] === 'sale' || $data['mode'] === 'return';
        $data['quote_number'] = $this->quote_number;
        $data['work_order_number'] = $this->work_order_number;
        $data['buyer'] = $this->buyer();
        // #350: the return's two fields beside Complete, while the cart is a return (only with the rules on: the engine's
        // own pages stay as they were)
        if ($this->return_rules) {
            $data['return'] = Returns::is_return($data['mode'], $this->cart->lines) ? [
                'receipt' => $this->return_receipt,
                'code' => $this->return_code,
                'text' => $this->return_text,
                'error' => (string) ($data['return_error'] ?? ''),
                'checked' => !empty($data['return_checked']),
            ] : null;
        }
        unset($data['return_error'], $data['return_checked']);

        $page = $this->page('sales/register', $data, $this->cart->lines);
        // the page's own forms: Complete offered, the amount tendered field
        $has_customer = array_key_exists('customer_id', $data);
        $due = isset($data['payments'][Payment::DUE]);
        $page['ui'] = [
            'amount_tendered' => $this->display->currency_no_money($data['amount_due']),
            'amount_tendered_cash_mode' => $this->display->currency_no_money($data['cash_amount_due']),
            'complete_offered' => $this->cart->count() > 0 && ($data['pos_mode'] ? ($data['payments_cover_total'] && (!$due || $has_customer)) : $has_customer),
        ];
        $page['item_taxes'] = $this->cart_taxes()['item_taxes'];

        return $page;
    }

    /** A saved sale's receipt / invoice / quote / work order page */
    private function document_page(string $view, array $data): array
    {
        $lines = [];
        foreach ($this->cart->printable() as $i => $line) {
            $lines[$i] = $line;
        }
        $flags = $data['flags'];
        $data['flags'] = [];
        foreach ($this->cart->printable() as $i => $line) {
            $data['flags'][$i] = $flags[$line->line] ?? null;
        }

        return $this->page($view, $data, $lines);
    }

    /** Sales::_load_sale_data() (on a fresh register): the receipt printed again from the saved rows */
    private function load_sale_data(int $sale_id): array
    {
        $this->clear_all();
        $this->payments->reset_cash_rounding();
        $sale = $this->store->rows('sales', ['sale_id' => $sale_id])[0];
        $this->copy_entire_sale($sale_id);
        $data = [];
        $data['payments'] = $this->payments->copy();
        $data['selected_payment_type'] = $this->selected_payment_type;
        // a reprint is the sale as it was saved (#231; BIR: a receipt printed again must say what the sale was; owner,
        // 2026-11-07, dialog "Oo, gawin"): its VAT lines, the totals they make and each line's T come from its own
        // stored rows (sales_taxes, sales_items_taxes), never from today's rates, a rate deleted since, or the in-price /
        // on-top setting as it is now. Before, the totals were worked out again (cart_taxes()): 12% made 13% reprinted
        // 195.80 as 194.87, and "added on top" since reprinted 211.75 as 227.40 under the same "12% VAT 12.70" line.
        $data['flags'] = $this->saved_flags($sale_id);
        $stored = $this->store->rows('sales_taxes', ['sale_id' => $sale_id]);
        usort($stored, fn ($a, $b) => ($a['print_sequence'] <=> $b['print_sequence']) ?: strcasecmp((string) $a['tax_group'], (string) $b['tax_group']) ?: $a['sales_taxes_id'] <=> $b['sales_taxes_id']);
        $data['taxes'] = [];
        foreach ($stored as $i => $row) {
            $data['taxes'][$i] = [
                'tax_type' => (int) $row['tax_type'], 'tax_group' => $row['tax_group'],
                'sale_tax_basis' => Schema::num('sales_taxes', 'sale_tax_basis', $row['sale_tax_basis']),
                'sale_tax_amount' => Schema::num('sales_taxes', 'sale_tax_amount', $row['sale_tax_amount']),
                'print_sequence' => $row['print_sequence'], 'name' => $row['name'],
                'tax_rate' => Schema::num('sales_taxes', 'tax_rate', $row['tax_rate']),
                'sales_tax_code_id' => $row['sales_tax_code_id'], 'jurisdiction_id' => $row['jurisdiction_id'],
                'tax_category_id' => $row['tax_category_id'], 'rounding_code' => (int) $row['rounding_code'],
            ];
        }
        $data['discount'] = $this->cart->discount();
        $customer = $this->customer_id === -1 ? null : $this->store->customer($this->customer_id);
        $data['discount_code'] = $customer === null ? '' : (string) ($customer['discount_code'] ?? '');
        $totals = $this->get_totals($data['taxes']);
        $data += $this->totals_data($totals);
        $data['subtotal'] = $totals['subtotal'];
        $data['cash_mode'] = $this->payments->cash_mode;
        if ($this->payments->cash_mode && ($this->selected_payment_type === Payment::CASH || $totals['payment_total']->gt(0))) {
            $data['total'] = $totals['cash_total'];
            $data['amount_due'] = $totals['cash_amount_due'];
        } else {
            $data['total'] = $totals['total'];
            $data['amount_due'] = $totals['amount_due'];
        }
        $data['amount_change'] = $data['amount_due']->neg();
        $this->customer_data($this->customer_id, $data, false);
        $data['sale_id_num'] = $sale_id;
        $data['sale_id'] = '#' . $sale_id;
        $data['invoice_number'] = $sale['invoice_number'];
        $data['quote_number'] = $sale['quote_number'];
        $data['sale_status'] = (int) $sale['sale_status'];
        $data['price_work_orders'] = false;

        return $this->page('sales/receipt', $data, $this->cart->lines);
    }

    /**
     * A saved sale's taxed marks (the receipt's T, #231): a line is taxed when its item carried a tax amount when it was
     * sold (sales_items_taxes), as Tax::cart_taxes() marked it then; never from today's rates
     * @return array<int|string, string> cart line => "T" / " "
     */
    private function saved_flags(int $sale_id): array
    {
        $taxed = [];
        foreach ($this->store->rows('sales_items_taxes', ['sale_id' => $sale_id]) as $row) {
            if (!Schema::num('sales_items_taxes', 'item_tax_amount', $row['item_tax_amount'])->is_zero()) {
                $taxed[(int) $row['item_id']] = true;
            }
        }
        $flags = [];
        foreach ($this->cart->lines as $key => $line) {
            $flags[$key] = isset($taxed[(int) $line->item_id]) ? 'T' : ' ';
        }

        return $flags;
    }

    /** The discount on the page was summed by get_discount() (a line of the cart had a discount above 0) */
    private function cart_had_discount(): bool
    {
        foreach ($this->cart->lines as $line) {
            if ($line->discount->gt(0)) {
                return true;
            }
        }

        return false;
    }

    /** Sales::_load_customer_data(): returns the customer row (null for a walk-in) and adds its page fields */
    private function customer_data(int $customer_id, array &$data, bool $stats): ?array
    {
        if ($customer_id === -1) {
            return null;
        }
        $customer = $this->store->customer($customer_id);
        $data['customer_id'] = $customer_id;
        $data['customer_discount'] = $customer === null ? '' : Schema::num('customers', 'discount', $customer['discount']);
        $data['customer_discount_type'] = $customer['discount_type'] ?? '';
        $data['customer_discount_code'] = $customer['discount_code'] ?? '';
        if ($customer !== null && $customer['package_id'] !== null) {
            $package = $this->store->package($customer['package_id']);
            $data['customer_rewards'] = [
                'package_id' => $customer['package_id'],
                'points' => empty($customer['points']) ? 0 : $customer['points'],
                'package_name' => $package['package_name'] ?? null,
            ];
        }
        if ($stats) {
            $data['customer_total'] = (new Takings($this->shop, $this->store))->customer_total($customer_id);
        }

        return $customer;
    }

    /**
     * The page as a view model: the amounts the view shows (Num), its lines, taxes and payments, and what it prints
     * ('display': Display::currency() and friends)
     *
     * @param array<int|string, Line> $lines
     */
    private function page(string $view, array $data, array $lines): array
    {
        $page = ['view' => $view];
        foreach (['mode', 'subtotal', 'tax_exclusive_subtotal', 'discount', 'discount_code', 'prediscount_subtotal', 'total', 'non_cash_total', 'cash_total', 'amount_due', 'non_cash_amount_due', 'cash_amount_due', 'amount_change', 'payments_total', 'payments_cover_total', 'cash_rounding', 'cash_mode', 'item_count', 'total_units', 'selected_payment_type', 'invoice_number', 'quote_number', 'work_order_number', 'sale_id', 'sale_id_num', 'sale_status', 'cur_giftcard_value', 'cur_rewards_value', 'customer_id', 'customer_discount', 'customer_discount_type', 'customer_discount_code', 'customer_total', 'price_work_orders', 'print_price_info', 'error', 'warning', 'success', 'pos_mode', 'customer_rewards', 'vat_exempt', 'buyer', 'return'] as $key) {
            if (array_key_exists($key, $data)) {
                $page[$key] = $data[$key];
            }
        }
        $page['lines'] = [];
        $display_lines = [];
        // a special-discount sale (#99): which lines the code covers (the register's and the receipts' marks)
        $code = $this->special_code();
        $exempt = $code !== '' && $this->is_vat_exempt_sale();
        $special = $code === '' ? null : ['code' => $code, 'lines' => 0, 'covered' => 0, 'vat_exempt' => 0];
        foreach ($lines as $key => $line) {
            $row = [
                'line' => $line->line, 'item_id' => $line->item_id, 'quantity' => $line->quantity, 'price' => $line->price,
                'discount' => $line->discount, 'discount_type' => $line->discount_type, 'total' => $line->total,
                'discounted_total' => $line->discounted_total, 'print_option' => $line->print_option,
                'stock_type' => $line->stock_type, 'item_type' => $line->item_type, 'tax_category_id' => $line->tax_category_id,
                'is_serialized' => $line->is_serialized,
                // what the register's and the receipt's views print beside the amounts
                'name' => $line->name, 'item_number' => $line->item_number, 'description' => $line->description,
                'serialnumber' => $line->serialnumber, 'allow_alt_description' => $line->allow_alt_description,
                'item_location' => $line->item_location, 'in_stock' => $line->in_stock,
            ];
            $flag = $data['flags'][$key] ?? null;
            if ($flag !== null) {
                $row['taxed_flag'] = $flag;
            }
            $row['discount_amount'] = Cart::item_discount($this->shop, $line->quantity, $line->price, $line->discount, $line->discount_type);
            if ($special !== null) {
                $row['special'] = $this->line_special($line, $code, $exempt);
                $special['lines']++;
                $special['covered'] += $row['special']['covered'] ? 1 : 0;
                $special['vat_exempt'] += $row['special']['vat_exempt'] ? 1 : 0;
            }
            $page['lines'][] = $row;
            $display_lines[] = [
                'price' => $this->display->currency($line->price),
                'quantity' => $this->display->quantity($line->quantity),
                'total' => $this->display->currency($line->total),
                'discounted_total' => $this->display->currency($line->discounted_total),
            ];
        }
        if ($special !== null) {
            $page['special'] = $special;
        }
        $page['taxes'] = [];
        foreach ($data['taxes'] ?? [] as $key => $tax) {
            $page['taxes'][] = ['key' => (string) $key] + $tax;
        }
        $page['payments'] = [];
        foreach ($data['payments'] ?? [] as $key => $payment) {
            $page['payments'][] = ['key' => (string) $key, 'payment_type' => $payment->payment_type, 'payment_amount' => $payment->payment_amount, 'cash_refund' => $payment->cash_refund, 'cash_adjustment' => $payment->cash_adjustment];
        }

        $display = [];
        foreach (['subtotal', 'total', 'non_cash_total', 'cash_total', 'prediscount_subtotal', 'payments_total', 'amount_due', 'cash_amount_due', 'amount_change'] as $key) {
            if (isset($data[$key]) && $data[$key] instanceof Num) {
                $display[$key] = $this->display->currency($data[$key]);
            }
        }
        if (isset($data['discount'])) {
            // get_discount() is 0.0 unless a line has a discount; then it is bcmath text, and "0.0000" negated
            // prints "-₱0.00"
            $display['discount_negated'] = $this->display->currency($data['discount']->neg(), $data['discount']->is_zero() && $this->cart_had_discount());
        }
        $display['taxes'] = [];
        foreach ($page['taxes'] as $tax) {
            $display['taxes'][] = $tax['tax_rate']->float14()->text() . '% ' . $tax['tax_group'] . ' ' . $this->display->currency_tax($tax['sale_tax_amount']);
        }
        $display['lines'] = $display_lines;
        $display['payments'] = [];
        foreach ($data['payments'] ?? [] as $payment) {
            $display['payments'][] = $payment->payment_type . ' ' . $this->display->currency($payment->payment_amount->neg(), $payment->payment_amount->is_zero() && $payment->decimal_text);
        }
        $page['display'] = $display;

        return $page;
    }
}
