<?php
namespace Radiance\Pos;

/**
 * Receiving stock (with Radiance's rules, behaviour 30): a line is received in packs (receiving_quantity), its total is
 * packs x pack size x the SELLING price (SRP), typing a new cost or SRP updates the item, and the stored discount is
 * always 0. Completing adds packs x pack size to the stock and writes the inventory row "RECV n".
 *
 * A line is an array: line, item_id, item_location, description, serialnumber, expiration, quantity (Num),
 * discount (Num|null), discount_type, in_stock (Num), cost (Num), srp (Num), receiving_quantity (Num), total (Num).
 *
 * Besides the golden master's flow (receive, return, kits): the requisition (Receivings::requisition_complete: each
 * line moves from the stock source to the destination), the reprint of a saved receiving (Receivings::receipt) and,
 * after a save, what each line did to the item ($saved: the prices before and after, the quantity received), from
 * which the receivings module writes the shop's notices in the same transaction.
 */
final class Receiving
{
    /** @var array<int, array> */
    public array $cart = [];
    public ?string $mode = null;
    public int $supplier_id = -1;
    public string $comment = '';
    public ?string $reference = null;
    /** the stock source: where lines are received, or taken from in a requisition */
    public int $location = 1;
    /** the stock destination of a requisition */
    public int $destination = 1;
    /**
     * The locations the person receives at (Receivings::open: their receivings grants), every line's location checked
     * against them on Finish (Aikido: a return of a receipt from another location copies that location's lines); null:
     * any, as the engine's tests
     * @var list<int>|null
     */
    public ?array $receive_at = null;
    /**
     * What the last save did, per line in cart order: item_id, location, name, received (Num: packs x pack size),
     * cost_before, srp_before, cost, srp (Num), prices_changed (bool)
     * @var list<array<string, mixed>>
     */
    public array $saved = [];

    private Shop $shop;
    private Display $display;

    public function __construct(private Store $store, private int $person_id, private \DateTimeImmutable $now)
    {
        $this->boot();
    }

    private function boot(): void
    {
        $this->shop = new Shop($this->store->config());
        $this->display = new Display($this->shop);
    }

    public function get_mode(): string
    {
        $this->mode ??= 'receive';

        return $this->mode;
    }

    public function index(): array
    {
        $this->boot();

        return $this->reload();
    }

    public function select_supplier(string $supplier_id): array
    {
        $this->boot();
        if ($this->store->supplier($supplier_id) !== null) {
            $this->supplier_id = (int) $supplier_id;
        }

        return $this->reload();
    }

    public function change_mode(string $mode): array
    {
        $this->boot();
        $this->reference = null;
        $this->mode = $mode;

        return $this->reload();
    }

    /** Receivings::add(): an item, a kit, or in return mode a whole receiving ("RECV 1" or its reference) */
    public function add(string $item): array
    {
        $this->boot();
        $data = [];
        $mode = $this->get_mode();
        // radiance-pos's "order" mode (an order to the supplier, modules/orders; never completed here) adds as receive
        $quantity = Num::int($mode === 'receive' || $mode === 'requisition' || $mode === 'order' ? 1 : -1);
        $discount = Num::of($this->shop->get('default_receivings_discount'));
        $discount_type = (int) $this->shop->get('default_receivings_discount_type');
        if ($mode === 'return' && $this->is_valid_receipt($item)) {
            $this->return_entire_receiving($item);
        } elseif ($this->is_valid_item_kit($item)) {
            $pieces = explode(' ', $item);
            $kit_id = count($pieces) > 1 ? $pieces[1] : $item;
            foreach ($this->store->kit_items($kit_id) as $component) {
                $this->add_item((string) $component['item_id'], $component['quantity'], $this->location, $discount, $discount_type);
            }
        } elseif (!$this->add_item($item, $quantity, $this->location, $discount, $discount_type)) {
            $data['error'] = ['key' => 'receivings_unable_to_add_item'];
        }

        return $this->reload($data);
    }

    /**
     * radiance-pos: one item, by its id only (never a kit or an item number), at the stock source with this quantity,
     * pack and cost (null: the item's), as add() makes a line: an order's lines filling the screen (modules/orders).
     * False when the item is not there or deleted.
     */
    public function add_item_id(int $item_id, Num $quantity, Num $pack, ?Num $cost = null): bool
    {
        $this->boot();
        $discount = Num::of($this->shop->get('default_receivings_discount'));
        $discount_type = (int) $this->shop->get('default_receivings_discount_type');
        if ($item_id <= 0 || !$this->add_item((string) $item_id, $quantity, $this->location, $discount, $discount_type, $pack)) {
            return false;
        }
        foreach ($this->cart as $key => $line) {
            if ($line['item_id'] === $item_id && $line['item_location'] === $this->location) {
                if ($cost !== null) {
                    $this->cart[$key]['cost'] = $cost;
                }
                $line = $this->cart[$key];
                $this->cart[$key]['total'] = $this->item_total($line['quantity'], $line['srp'], $line['discount'], $line['discount_type'], $line['receiving_quantity']);
            }
        }

        return true;
    }

    /** Receivings::edit_item(): cost, srp, quantity and the pack as the line form posts them */
    public function edit_item(int $line, array $post): array
    {
        $this->boot();
        $data = [];
        $cost = $this->display->parse($post['cost'] ?? null);
        $srp = $this->display->parse($post['srp'] ?? null);
        $quantity = $this->display->parse($post['quantity'] ?? null);
        $discount_type = array_key_exists('discount_type', $post) && $post['discount_type'] !== null ? (int) $post['discount_type'] : null;
        $discount = isset($post['discount']) && $post['discount'] !== '' ? $this->display->parse($post['discount']) : null;
        $receiving_quantity = Num::of((string) ($post['receiving_quantity'] ?? ''));
        $valid = true;
        foreach (['cost' => $cost, 'srp' => $srp, 'quantity' => $quantity] as $field => $value) {
            if (trim((string) ($post[$field] ?? '')) === '' || $value === null) {
                $valid = false;
            }
        }
        // a cost or SRP below zero would be written onto the item (save()), and a pack of no units or fewer is no pack;
        // a discount below zero would raise the line instead (Aikido: Improper Input Validation)
        if (($cost !== null && $cost->sign() < 0) || ($srp !== null && $srp->sign() < 0) || $receiving_quantity->sign() <= 0
            || ($discount !== null && $discount->sign() < 0)) {
            $valid = false;
        }
        if ($valid && isset($this->cart[$line])) {
            $item = &$this->cart[$line];
            $item['description'] = (string) ($post['description'] ?? '');
            $item['serialnumber'] = (string) ($post['serialnumber'] ?? '');
            $item['expiration'] = (string) ($post['exp_date'] ?? '');
            $item['quantity'] = $quantity;
            $item['receiving_quantity'] = $receiving_quantity;
            $item['discount'] = $discount;
            if ($discount_type !== null) {
                $item['discount_type'] = $discount_type;
            }
            $item['cost'] = $cost;
            $item['srp'] = $srp;
            $item['total'] = $this->item_total($quantity, $srp, $discount, $discount_type ?? Line::PERCENT, $receiving_quantity);
            unset($item);
        } elseif (!$valid) {
            $data['error'] = ['key' => 'receivings_error_editing_item'];
        }

        return $this->reload($data);
    }

    public function delete_item(int $line): array
    {
        $this->boot();
        unset($this->cart[$line]);

        return $this->reload();
    }

    /** Receivings::complete(): saves the receiving and returns its receipt */
    public function complete(?string $payment_type, ?string $amount_tendered): array
    {
        $this->boot();
        if ($this->outside_locations([])) {
            return $this->reload(['error' => ['key' => 'rpos_receivings_line_branch']]);
        }
        $data = ['mode' => $this->get_mode(), 'total' => $this->total(), 'reference' => $this->reference, 'payment_type' => $payment_type, 'stock_location' => $this->location];
        if ($amount_tendered !== null && $amount_tendered !== '') {
            $data['amount_tendered'] = $amount_tendered;
            $data['amount_change'] = $this->display->currency(Num::of($amount_tendered)->sub($data['total']));
        }
        $id = $this->save($payment_type);
        $data['receiving_id'] = 'RECV ' . $id;
        if ($id === -1) {
            $data['error_message'] = ['key' => 'receivings_transaction_failed'];
        }
        $page = $this->page('receivings/receipt', $data);
        $this->cart = [];
        $this->mode = null;
        $this->supplier_id = -1;
        $this->comment = '';
        $this->reference = null;

        return $page;
    }

    /**
     * Receivings::requisition_complete(): from the stock source to the destination, each line becomes two, + its
     * quantity at the destination and - at the source (at the item's current cost and SRP, so no price changes), then
     * the receiving is saved as complete() saves it. Kept from the line: its pack (so a line shown "x1" moves one, not
     * the item's full pack). No money moves: the two lines carry no discount.
     */
    public function requisition_complete(): array
    {
        $this->boot();
        if ($this->location === $this->destination) {
            return $this->reload(['error' => ['key' => 'receivings_error_requisition']]);
        }
        if ($this->outside_locations([$this->location, $this->destination])) {
            return $this->reload(['error' => ['key' => 'rpos_receivings_line_branch']]);
        }
        foreach ($this->cart as $item) {
            unset($this->cart[$item['line']]);
            $this->add_item((string) $item['item_id'], $item['quantity'], $this->destination, Num::zero(), Line::PERCENT, $item['receiving_quantity']);
            $this->add_item((string) $item['item_id'], $item['quantity']->neg(), $this->location, Num::zero(), Line::PERCENT, $item['receiving_quantity']);
        }

        return $this->complete(null, null);
    }

    /**
     * Receivings::receipt(): a saved receiving printed again, its lines as saved: the cost and SRP it was received at
     * (never the item's current prices; C-022), deleted items included, in line order (the receipt prints the last
     * first, as at completion). Null when there is no such receiving. The cart in progress is left alone.
     */
    public function receipt(int $receiving_id): ?array
    {
        $this->boot();
        $receiving = $this->store->rows('receivings', ['receiving_id' => $receiving_id])[0] ?? null;
        if ($receiving === null) {
            return null;
        }
        $lines = [];
        foreach ($this->store->rows('receivings_items', ['receiving_id' => $receiving_id]) as $row) {
            $quantity = Schema::num('receivings_items', 'quantity_purchased', $row['quantity_purchased']);
            $srp = Schema::num('receivings_items', 'item_unit_price', $row['item_unit_price']);
            $discount = Schema::num('receivings_items', 'discount', $row['discount']);
            $receiving_quantity = Schema::num('receivings_items', 'receiving_quantity', $row['receiving_quantity']);
            $expiration = '';
            if ($row['expiration'] !== null && ($date = \DateTime::createFromFormat('!Y-m-d', (string) $row['expiration'])) !== false) {
                $expiration = $date->format($this->shop->get('dateformat', 'm/d/Y'));
            }
            $lines[(int) $row['line']] = [
                'line' => (int) $row['line'], 'item_id' => (int) $row['item_id'], 'item_location' => (int) $row['item_location'],
                'description' => (string) $row['description'], 'serialnumber' => (string) $row['serialnumber'], 'expiration' => $expiration,
                'quantity' => $quantity, 'discount' => $discount, 'discount_type' => (int) $row['discount_type'],
                'in_stock' => $this->store->stock((int) $row['item_id'], (int) $row['item_location']),
                'cost' => Schema::num('receivings_items', 'item_cost_price', $row['item_cost_price']), 'srp' => $srp,
                'receiving_quantity' => $receiving_quantity,
                'total' => $this->item_total($quantity, $srp, $discount, (int) $row['discount_type'], $receiving_quantity),
            ];
        }
        ksort($lines);
        $cart = $this->cart;
        $this->cart = $lines;
        $total = $this->total();
        $page = $this->page('receivings/receipt', [
            'total' => $total, 'receiving_id' => 'RECV ' . $receiving_id, 'payment_type' => $receiving['payment_type'],
            'reference' => $receiving['reference'], 'stock_location' => $lines === [] ? $this->location : (int) reset($lines)['item_location'],
        ]);
        $this->cart = $cart;

        return $page;
    }

    /** A line's total: packs x pack size x price, less the discount */
    public function item_total(Num $quantity, Num $price, ?Num $discount, int $discount_type, Num $receiving_quantity): Num
    {
        $w = $this->shop->scale;
        $total = Num::bc_mul(Num::bc_mul($quantity, $receiving_quantity, $w), $price, $w);
        $discount_amount = $discount ?? Num::zero();
        if ($discount_type === Line::PERCENT) {
            $discount_amount = Num::bc_mul($total, Num::bc_div($discount ?? Num::zero(), 100, $w), $w);
        }

        return Num::bc_sub($total, $discount_amount, $w);
    }

    public function total(): Num
    {
        $total = Num::zero();
        foreach ($this->cart as $item) {
            $total = Num::bc_add($total, $this->item_total($item['quantity'], $item['srp'], $item['discount'], $item['discount_type'], $item['receiving_quantity']), $this->shop->scale);
        }

        return $total;
    }

    /** An item added to the receiving (or a requisition's line) */
    private function add_item(string $key, Num $quantity, int $location, ?Num $discount, int $discount_type, ?Num $receiving_quantity = null, ?string $description = null, ?string $serialnumber = null, ?string $expiration = null, bool $include_deleted = false): bool
    {
        $item_id = $this->store->receivable_item_id($key, $include_deleted);
        if ($item_id === null) {
            return false;
        }
        $maxkey = 0;
        $existing = null;
        foreach ($this->cart as $item) {
            if ($maxkey <= $item['line']) {
                $maxkey = $item['line'];
            }
            if ($item['item_id'] === $item_id && $item['item_location'] === $location) {
                $existing = $item['line'];
            }
        }
        $info = $this->store->item($item_id);
        $cost = Schema::num('items', 'cost_price', $info['cost_price']);
        $srp = Schema::num('items', 'unit_price', $info['unit_price']);
        $receiving_quantity ??= Schema::num('items', 'receiving_quantity', $info['receiving_quantity']);
        if ($existing !== null) {
            $line = &$this->cart[$existing];
            $line['quantity'] = $line['quantity']->add($quantity);
            $line['total'] = $this->item_total($line['quantity'], $srp, $discount, $discount_type, $line['receiving_quantity']);
            unset($line);
        } else {
            $this->cart[$maxkey + 1] = [
                'line' => $maxkey + 1, 'item_id' => $item_id, 'item_location' => $location,
                'description' => $description !== null && $description !== '' ? $description : (string) $info['description'],
                'serialnumber' => $serialnumber ?? '', 'expiration' => $expiration ?? '',
                'quantity' => $quantity, 'discount' => $discount, 'discount_type' => $discount_type,
                'in_stock' => $this->store->stock($item_id, $location), 'cost' => $cost, 'srp' => $srp,
                'receiving_quantity' => $receiving_quantity,
                'total' => $this->item_total($quantity, $srp, $discount, $discount_type, $receiving_quantity),
            ];
        }

        return true;
    }

    private function is_valid_receipt(string $receipt): bool
    {
        if ($receipt === '') {
            return false;
        }
        $pieces = explode(' ', $receipt);
        if (count($pieces) === 2 && preg_match('/(RECV|KIT)/', $pieces[0])) {
            return ctype_digit($pieces[1]) && $this->store->rows('receivings', ['receiving_id' => (int) $pieces[1]]) !== [];
        }

        return $this->store->rows('receivings', ['reference' => $receipt]) !== [];
    }

    private function is_valid_item_kit(string $key): bool
    {
        if ($key === '' || $key === '0') {
            return false;
        }
        $pieces = explode(' ', $key);
        if (count($pieces) === 2 && preg_match('/(KIT)/i', $pieces[0])) {
            return $this->store->kit_exists($pieces[1]);
        }

        return !$this->shop->on('allow_duplicate_barcodes') && $this->store->kit_number_exists($key);
    }

    /**
     * A whole receiving returned: every line back, negative, with its supplier. The lines come in primary key order
     * (receiving_id, item_id, line), as a MySQL InnoDB read with no ORDER BY gives them, so the return's lines are
     * numbered as the shops' earlier returns were
     */
    private function return_entire_receiving(string $receipt): void
    {
        $pieces = explode(' ', $receipt);
        if (preg_match('/(RECV|KIT)/', $pieces[0])) {
            $receiving_id = (int) ($pieces[1] ?? 0);
        } else {
            $receiving_id = (int) ($this->store->rows('receivings', ['reference' => $receipt])[0]['receiving_id'] ?? 0);
        }
        $this->cart = [];
        $this->supplier_id = -1;
        $this->comment = '';
        $rows = $this->store->rows('receivings_items', ['receiving_id' => $receiving_id]);
        usort($rows, static fn (array $a, array $b): int => [(int) $a['item_id'], (int) $a['line']] <=> [(int) $b['item_id'], (int) $b['line']]);
        foreach ($rows as $row) {
            $this->add_item((string) $row['item_id'], Schema::num('receivings_items', 'quantity_purchased', $row['quantity_purchased'])->neg(), (int) $row['item_location'], Schema::num('receivings_items', 'discount', $row['discount']), (int) $row['discount_type'], Schema::num('receivings_items', 'receiving_quantity', $row['receiving_quantity']), $row['description'], $row['serialnumber'], $row['expiration'], true);
        }
        $receiving = $this->store->rows('receivings', ['receiving_id' => $receiving_id])[0] ?? null;
        $this->supplier_id = $receiving !== null && $receiving['supplier_id'] !== null ? (int) $receiving['supplier_id'] : -1;
    }

    /**
     * Whether a cart line, or one of $more, is at a location the person does not receive at
     * @param list<int> $more
     */
    private function outside_locations(array $more): bool
    {
        if ($this->receive_at === null) {
            return false;
        }
        foreach (array_merge($more, array_map(static fn (array $line): int => (int) $line['item_location'], $this->cart)) as $location) {
            if (!in_array($location, $this->receive_at, true)) {
                return true;
            }
        }

        return false;
    }

    /** Saves the receiving: its rows, the stock and the inventory lines; returns the receiving id */
    private function save(?string $payment_type): int
    {
        if ($this->cart === []) {
            return -1;
        }
        $now = $this->now->format('Y-m-d H:i:s');
        $this->saved = [];
        try {
            return $this->store->transaction(function () use ($payment_type, $now) {
                $saved = [];
                $id = $this->store->insert('receivings', [
                    'receiving_time' => $now,
                    'supplier_id' => $this->store->supplier($this->supplier_id) !== null ? $this->supplier_id : null,
                    'employee_id' => $this->person_id,
                    'payment_type' => $payment_type,
                    'comment' => $this->comment,
                    'reference' => $this->reference,
                ]);
                foreach ($this->cart as $item) {
                    $current = $this->store->item($item['item_id']);
                    $expiration = $item['expiration'] !== '' ? \DateTime::createFromFormat($this->shop->get('dateformat', 'm/d/Y'), $item['expiration']) : false;
                    $this->store->insert('receivings_items', [
                        'receiving_id' => $id,
                        'item_id' => $item['item_id'],
                        'line' => $item['line'],
                        'description' => $item['description'],
                        'serialnumber' => $item['serialnumber'],
                        'expiration' => $expiration ? $expiration->format('Y-m-d') : null,
                        'quantity_purchased' => $item['quantity'],
                        'receiving_quantity' => $item['receiving_quantity'],
                        // DECISIONS Q7: the discount the cart applied (the shop's default receivings discount on a line
                        // not edited since), so the saved receiving adds up to the total shown
                        'discount' => $item['discount'] ?? Num::zero(),
                        'discount_type' => $item['discount_type'],
                        'item_cost_price' => $item['cost'],
                        'item_unit_price' => $item['srp'],
                        'item_location' => $item['item_location'],
                    ]);
                    $received = $item['receiving_quantity']->is_zero() ? $item['quantity'] : $item['quantity']->mul($item['receiving_quantity']);
                    $cost = Schema::num('items', 'cost_price', $current['cost_price']);
                    $srp = Schema::num('items', 'unit_price', $current['unit_price']);
                    $changed = !$cost->eq($item['cost']) || !$srp->eq($item['srp']);
                    if ($changed) {
                        $this->store->update('items', ['item_id' => $item['item_id']], ['cost_price' => $item['cost'], 'unit_price' => $item['srp']]);
                    }
                    $saved[] = ['item_id' => (int) $item['item_id'], 'location' => (int) $item['item_location'], 'name' => (string) $current['name'],
                        'received' => $received, 'cost_before' => $cost, 'srp_before' => $srp, 'cost' => $item['cost'], 'srp' => $item['srp'], 'prices_changed' => $changed];
                    $stock = $this->store->stock($item['item_id'], $item['item_location'])->add($received);
                    if ($this->store->rows('item_quantities', ['item_id' => $item['item_id'], 'location_id' => $item['item_location']]) === []) {
                        $this->store->insert('item_quantities', ['item_id' => $item['item_id'], 'location_id' => $item['item_location'], 'quantity' => $stock]);
                    } else {
                        $this->store->update('item_quantities', ['item_id' => $item['item_id'], 'location_id' => $item['item_location']], ['quantity' => $stock]);
                    }
                    $this->store->insert('inventory', [
                        'trans_date' => $now,
                        'trans_items' => $item['item_id'],
                        'trans_user' => $this->person_id,
                        'trans_location' => $item['item_location'],
                        'trans_comment' => 'RECV ' . $id,
                        'trans_inventory' => $received,
                    ]);
                }
                $this->saved = $saved;

                return $id;
            });
        } catch (StoreError) {
            return -1;
        }
    }

    private function reload(array $data = []): array
    {
        $data['mode'] = $this->get_mode();
        $data['total'] = $this->total();
        $data['reference'] = $this->reference;

        return $this->page('receivings/receiving', $data);
    }

    private function page(string $view, array $data): array
    {
        $page = ['view' => $view];
        foreach (['mode', 'total', 'receiving_id', 'payment_type', 'amount_tendered', 'amount_change', 'reference', 'error', 'error_message', 'stock_location'] as $key) {
            if (array_key_exists($key, $data)) {
                $page[$key] = $data[$key];
            }
        }
        $page['lines'] = [];
        $display = ['total' => $this->display->currency($data['total']), 'lines' => []];
        foreach ($this->cart as $item) {
            $page['lines'][] = [
                'line' => $item['line'], 'item_id' => $item['item_id'], 'quantity' => $item['quantity'],
                'receiving_quantity' => $item['receiving_quantity'], 'cost' => $item['cost'], 'srp' => $item['srp'],
                'discount' => $item['discount'], 'discount_type' => $item['discount_type'], 'total' => $item['total'],
                'item_location' => $item['item_location'], 'in_stock' => $item['in_stock'], 'description' => $item['description'],
                'serialnumber' => $item['serialnumber'], 'expiration' => $item['expiration'],
            ];
            $display['lines'][] = ['cost' => $this->display->currency($item['cost']), 'srp' => $this->display->currency($item['srp']), 'quantity' => $this->display->quantity($item['quantity']), 'total' => $this->display->currency($item['total'])];
        }
        $page['display'] = $display;
        if ($view === 'receivings/receiving') {
            $page['ui'] = [];
        }

        return $page;
    }
}
