<?php
require_once __DIR__ . '/Order_rules.php';

/**
 * The orders' reads and writes (migrations/0007: rpos_orders, rpos_order_items, rpos_order_received). Saving an order
 * writes only these tables: no stock, cost, SRP, inventory row or notice (owner's brief, #77). Receiving one is an
 * ordinary receiving (core/Pos Receiving, modules/receivings) that also notes here, in its own transaction, what it
 * brought in for the order (record_receipt); deleting that receiving takes the note away again (forget_receiving).
 * Times are the shop's own (Y-m-d H:i:s).
 */
final class Order_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * A new order and its lines, in one transaction
     * @param array{supplier_id: int, location_id: int, employee_id: int, comment: string, source?: string} $order
     * @param list<array{item_id: int, quantity: int, receiving_quantity: int, cost_price: int, basis?: ?array}> $lines
     */
    public function create(array $order, array $lines, string $now): int
    {
        return $this->db->transaction(function (object $db) use ($order, $lines, $now): int {
            $id = $db->insert('rpos_orders', [
                'supplier_id' => $order['supplier_id'], 'location_id' => $order['location_id'], 'employee_id' => $order['employee_id'],
                'status' => 'open', 'comment' => $order['comment'], 'source' => $order['source'] ?? 'register', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->insert_lines($db, $id, $lines);

            return $id;
        });
    }

    /**
     * An open order changed in the Receivings screen: its supplier, location, note and every line again. False (nothing
     * written) when it is no longer open: sent, received or cancelled meanwhile.
     * @param array{supplier_id: int, location_id: int, comment: string} $order
     */
    public function replace(int $order_id, array $order, array $lines, string $now): bool
    {
        return $this->db->transaction(function (object $db) use ($order_id, $order, $lines, $now): bool {
            $changed = $db->exec(
                "UPDATE {rpos_orders} SET supplier_id = :supplier, location_id = :location, comment = :comment, updated_at = :now WHERE order_id = :id AND status = 'open'",
                ['supplier' => $order['supplier_id'], 'location' => $order['location_id'], 'comment' => $order['comment'], 'now' => $now, 'id' => $order_id]
            );
            if ($changed !== 1) {
                return false;
            }
            $db->exec('DELETE FROM {rpos_order_items} WHERE order_id = :id', ['id' => $order_id]);
            $this->insert_lines($db, $order_id, $lines);

            return true;
        });
    }

    private function insert_lines(object $db, int $order_id, array $lines): void
    {
        $n = 0;
        foreach ($lines as $line) {
            $db->insert('rpos_order_items', [
                'order_id' => $order_id, 'line' => ++$n, 'item_id' => (int) $line['item_id'], 'quantity' => (int) $line['quantity'],
                'receiving_quantity' => (int) $line['receiving_quantity'] > 0 ? (int) $line['receiving_quantity'] : 1000,
                'cost_price' => (int) $line['cost_price'],
                'basis' => isset($line['basis']) && is_array($line['basis']) ? json_encode($line['basis']) : null,
            ]);
        }
    }

    /** @return array<string, mixed>|null the order with its supplier, location and who made it */
    public function order(int $order_id): ?array
    {
        return $this->db->row(
            'SELECT o.*, s.company_name, s.agency_name, s.account_number, s.deleted AS supplier_deleted, sp.first_name AS supplier_first_name, sp.last_name AS supplier_last_name,'
            . ' sp.email AS supplier_email, sp.phone_number AS supplier_phone, sp.address_1 AS supplier_address, sp.city AS supplier_city, sp.zip AS supplier_zip,'
            . ' l.location_name, e.first_name AS employee_first_name, e.last_name AS employee_last_name'
            . ' FROM {rpos_orders} o LEFT JOIN {suppliers} s ON s.person_id = o.supplier_id LEFT JOIN {people} sp ON sp.person_id = o.supplier_id'
            . ' LEFT JOIN {stock_locations} l ON l.location_id = o.location_id LEFT JOIN {people} e ON e.person_id = o.employee_id WHERE o.order_id = :id',
            ['id' => $order_id]
        );
    }

    /**
     * The order's lines in order, with the item and what came in so far
     * @return list<array<string, mixed>> + ordered, received (units x 1000), basis (array|null)
     */
    public function lines(int $order_id): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT li.*, i.name, i.item_number, i.deleted AS item_deleted, i.cost_price AS item_cost_price, COALESCE((SELECT SUM(r.quantity) FROM {rpos_order_received} r'
            . ' WHERE r.order_id = li.order_id AND r.line = li.line), 0) AS received FROM {rpos_order_items} li LEFT JOIN {items} i ON i.item_id = li.item_id'
            . ' WHERE li.order_id = :id ORDER BY li.line',
            ['id' => $order_id]
        ) as $row) {
            $row['line'] = (int) $row['line'];
            $row['item_id'] = (int) $row['item_id'];
            $row['ordered'] = Order_rules::ordered_units((int) $row['quantity'], (int) $row['receiving_quantity']);
            $row['received'] = (int) $row['received'];
            $basis = is_string($row['basis']) ? json_decode($row['basis'], true) : null;
            $row['basis'] = is_array($basis) ? $basis : null;
            $out[] = $row;
        }

        return $out;
    }

    /**
     * The order's money total: packs x pack size x cost on each line, in centavos, rounded half up
     * @param list<array{quantity: int|string, receiving_quantity: int|string, cost_price: int|string}> $lines
     */
    public static function total(array $lines): int
    {
        // exact decimals (packs and pack size to 3 places, the cost to 2: 8 places), then to the centavo
        $sum = \Radiance\Pos\Num::zero();
        foreach ($lines as $line) {
            $units = \Radiance\Pos\Num::bc_mul(\Radiance\Pos\Num::scaled((int) $line['quantity'], 3), \Radiance\Pos\Num::scaled((int) $line['receiving_quantity'], 3), 6);
            $sum = \Radiance\Pos\Num::bc_add($sum, \Radiance\Pos\Num::bc_mul($units, \Radiance\Pos\Num::scaled((int) $line['cost_price'], 2), 8), 8);
        }

        return $sum->round(2)->to_scaled(2);
    }

    /** @return list<array{receiving_id: int, receiving_time: string}> the receivings that brought something in for it */
    public function receivings(int $order_id): array
    {
        return array_map(static fn (array $r): array => ['receiving_id' => (int) $r['receiving_id'], 'receiving_time' => (string) $r['receiving_time']], $this->db->select(
            'SELECT DISTINCT r.receiving_id, v.receiving_time FROM {rpos_order_received} r LEFT JOIN {receivings} v ON v.receiving_id = r.receiving_id'
            . ' WHERE r.order_id = :id ORDER BY r.receiving_id',
            ['id' => $order_id]
        ));
    }

    /**
     * What is still to come of each item at a location: on the open, sent and partly received orders, each line's
     * ordered units less what came in (never below 0), x 1000; $except: the order being changed, not counted for itself
     * @return array<int, int> item_id => units
     */
    public function on_order(int $location_id, int $except = 0): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT li.item_id, li.quantity, li.receiving_quantity, COALESCE((SELECT SUM(r.quantity) FROM {rpos_order_received} r WHERE r.order_id = li.order_id AND r.line = li.line), 0) AS received"
            . " FROM {rpos_order_items} li JOIN {rpos_orders} o ON o.order_id = li.order_id WHERE o.status IN ('open', 'sent', 'partial') AND o.location_id = :location AND o.order_id <> :except",
            ['location' => $location_id, 'except' => $except]
        ) as $row) {
            $left = max(0, Order_rules::ordered_units((int) $row['quantity'], (int) $row['receiving_quantity']) - (int) $row['received']);
            $out[(int) $row['item_id']] = ($out[(int) $row['item_id']] ?? 0) + $left;
        }

        return array_filter($out, static fn (int $left): bool => $left > 0);
    }

    /**
     * After a receiving filled from the order is saved (inside its transaction): what each of its lines brought in
     * (the engine's $saved: item and packs x pack size) is shared over the order's lines of that item
     * (Order_rules::allocate), then the status follows. Items the order does not have are left out. False when the
     * order can no longer be received (cancelled or received meanwhile): nothing is written.
     * @param list<array{item_id: int, received: \Radiance\Pos\Num}> $saved
     */
    public function record_receipt(int $order_id, int $receiving_id, array $saved, string $now): bool
    {
        return $this->db->transaction(function (object $db) use ($order_id, $receiving_id, $saved, $now): bool {
            $order = $db->row('SELECT status FROM {rpos_orders} WHERE order_id = :id', ['id' => $order_id]);
            if ($order === null || !Order_rules::is_live((string) $order['status'])) {
                return false;
            }
            $lines = $this->lines($order_id);
            $by_item = [];
            foreach ($saved as $line) {
                $units = $line['received']->to_scaled(3);
                if ($units > 0) {
                    $by_item[(int) $line['item_id']] = ($by_item[(int) $line['item_id']] ?? 0) + $units;
                }
            }
            $wrote = false;
            foreach ($by_item as $item_id => $units) {
                foreach (Order_rules::allocate($lines, $item_id, $units) as $line_no => $take) {
                    $db->exec(
                        'INSERT INTO {rpos_order_received} (order_id, line, receiving_id, quantity) VALUES (:order, :line, :receiving, :q)'
                        . ' ON CONFLICT (order_id, line, receiving_id) DO UPDATE SET quantity = quantity + excluded.quantity',
                        ['order' => $order_id, 'line' => $line_no, 'receiving' => $receiving_id, 'q' => $take]
                    );
                    $wrote = true;
                }
            }
            if ($wrote) {
                $this->refresh_status($order_id, $now);
            }

            return true;
        });
    }

    /**
     * A receiving deleted (its stock went back out, Receivings_store::delete, in its transaction): what it brought in
     * for any order is no longer received, and those orders' statuses follow (a received order is partly received or
     * open / sent again)
     */
    public function forget_receiving(int $receiving_id, string $now): void
    {
        $orders = array_map('intval', array_column($this->db->select('SELECT DISTINCT order_id FROM {rpos_order_received} WHERE receiving_id = :id', ['id' => $receiving_id]), 'order_id'));
        if ($orders === []) {
            return;
        }
        $this->db->exec('DELETE FROM {rpos_order_received} WHERE receiving_id = :id', ['id' => $receiving_id]);
        foreach ($orders as $order_id) {
            $this->refresh_status($order_id, $now);
        }
    }

    /** The status the order's lines give it now (Order_rules::status_after), with when it was all received */
    public function refresh_status(int $order_id, string $now): string
    {
        $order = $this->db->row('SELECT status, sent_at, received_at FROM {rpos_orders} WHERE order_id = :id', ['id' => $order_id]);
        if ($order === null) {
            return '';
        }
        $status = Order_rules::status_after($this->lines($order_id), (string) $order['status'], $order['sent_at'] !== null);
        if ($status !== $order['status'] || ($status === 'received') !== ($order['received_at'] !== null)) {
            $this->db->exec('UPDATE {rpos_orders} SET status = :status, received_at = :received, updated_at = :now WHERE order_id = :id', [
                'status' => $status, 'received' => $status === 'received' ? ($order['received_at'] ?? $now) : null, 'now' => $now, 'id' => $order_id,
            ]);
        }

        return $status;
    }

    /** Cancel an order still coming (open, sent, partly received); false when it is not */
    public function cancel(int $order_id, int $person_id, string $now): bool
    {
        return $this->db->exec(
            "UPDATE {rpos_orders} SET status = 'cancelled', cancelled_at = :now, cancelled_by = :person, updated_at = :now WHERE order_id = :id AND status IN ('open', 'sent', 'partial')",
            ['now' => $now, 'person' => $person_id, 'id' => $order_id]
        ) === 1;
    }

    /** Emailed to the supplier: when, to whom, by whom, how many times; an open order is sent from now on */
    public function mark_sent(int $order_id, string $to, int $person_id, string $now): void
    {
        $this->db->exec(
            "UPDATE {rpos_orders} SET status = CASE WHEN status = 'open' THEN 'sent' ELSE status END, sent_at = :now, sent_to = :to, sent_by = :person,"
            . ' sent_count = sent_count + 1, updated_at = :now WHERE order_id = :id',
            ['now' => $now, 'to' => $to, 'person' => $person_id, 'id' => $order_id]
        );
    }

    /**
     * The orders list (modules/table): the person's locations, the statuses ticked (none: all), newest first. Search: the
     * number ("PO 12" or 12), the supplier, the note, and the items' names and numbers.
     * @param list<int> $locations
     * @param list<string> $statuses
     * @return array<string, mixed> Table_query's spec
     */
    public static function list_spec(array $locations, array $statuses): array
    {
        $where = ['o.location_id IN (' . ($locations === [] ? '0' : implode(', ', array_map('intval', $locations))) . ')'];
        $params = [];
        $statuses = array_values(array_intersect(Order_rules::STATUSES, $statuses));
        if ($statuses !== []) {
            $names = [];
            foreach ($statuses as $i => $status) {
                $names[] = ':status_' . $i;
                $params['status_' . $i] = $status;
            }
            $where[] = 'o.status IN (' . implode(', ', $names) . ')';
        }
        $total = '(SELECT COALESCE(SUM(li.quantity * li.receiving_quantity * li.cost_price), 0) FROM {rpos_order_items} li WHERE li.order_id = o.order_id)';

        return [
            'select' => 'o.order_id, o.status, o.created_at, o.sent_at, o.received_at, o.comment, o.location_id, s.company_name, sp.first_name AS supplier_first_name, sp.last_name AS supplier_last_name,'
                . ' l.location_name, (SELECT COUNT(*) FROM {rpos_order_items} li WHERE li.order_id = o.order_id) AS line_count, ' . $total . ' AS total_raw',
            'from' => '{rpos_orders} o LEFT JOIN {suppliers} s ON s.person_id = o.supplier_id LEFT JOIN {people} sp ON sp.person_id = o.supplier_id LEFT JOIN {stock_locations} l ON l.location_id = o.location_id',
            'where' => $where,
            'params' => $params,
            'sortable' => [
                'order_id' => 'o.order_id',
                'created_at' => 'o.created_at',
                'supplier_name' => 's.company_name',
                'location_name' => 'l.location_name',
                'status' => "CASE o.status WHEN 'open' THEN 1 WHEN 'sent' THEN 2 WHEN 'partial' THEN 3 WHEN 'received' THEN 4 ELSE 5 END",
                'sent_at' => 'o.sent_at',
                'total' => $total,
            ],
            'search' => ["'PO ' || o.order_id", 'CAST(o.order_id AS TEXT)', 's.company_name', 's.agency_name', 'o.comment',
                "(SELECT group_concat(i.name || ' ' || COALESCE(i.item_number, ''), ' ') FROM {rpos_order_items} li JOIN {items} i ON i.item_id = li.item_id WHERE li.order_id = o.order_id)"],
            'default_sort' => ['order_id', 'desc'],
            'tiebreak' => 'o.order_id',
        ];
    }
}
