<?php
use Radiance\Pos\Num;
use Radiance\Pos\Schema;

require_once dirname(__DIR__) . '/orders/lib/Order_store.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_links.php';

/**
 * The receivings module's reads and writes besides the money engine (core/Pos Receiving saves the receiving, its
 * lines, the stock and the item prices): who may receive where, the cart's item and supplier details, the notices
 * and attribute links a save adds (in the save's own transaction), and the Edit dialog's update, delete and the time a
 * receiving was made (its date lock, #199). Times are written in the shop's time zone.
 */
final class Receivings_store
{
    /** Attribute::SHOW_IN_RECEIVINGS */
    private const SHOW_IN_RECEIVINGS = 4;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /**
     * Stock_location::get_allowed_locations('receivings'): the locations whose receivings permission the person holds
     * (receivings_<location>), not deleted, by id
     * @return array<int, string>
     */
    public function locations(int $person_id): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT DISTINCT s.location_id, s.location_name FROM {stock_locations} s
             JOIN {permissions} p ON p.location_id = s.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND p.permission_id LIKE 'receivings%' AND s.deleted = 0 ORDER BY s.location_id",
            ['person' => $person_id]
        ) as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** @return array<int, string> every location's name (Stock_location::get_location_name), deleted ones too */
    public function location_names(): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations}') as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function item(int $item_id): ?array
    {
        return $this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $item_id]);
    }

    /** @return array<string, mixed>|null the supplier with its person (Supplier::get_info) */
    public function supplier(int $person_id): ?array
    {
        return $this->db->row('SELECT s.*, p.* FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.person_id = :id', ['id' => $person_id]);
    }

    public function person_name(int $person_id): string
    {
        $row = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $person_id]);

        return $row === null ? '' : $row['first_name'] . ' ' . $row['last_name'];
    }

    /** @return array<string, mixed>|null the receiving with its supplier (Receiving::get_info) */
    public function receiving(int $receiving_id): ?array
    {
        return $this->db->row(
            'SELECT r.*, s.company_name FROM {receivings} r LEFT JOIN {suppliers} s ON s.person_id = r.supplier_id WHERE r.receiving_id = :id',
            ['id' => $receiving_id]
        );
    }

    /**
     * Whether a receiving is one of the person's: a line at one of their receivings locations (Aikido IDOR: a receipt,
     * the Edit dialog and Delete never open a receiving made only at locations the person may not receive at). A
     * receiving with no lines is bound to no location, so it stays open to anyone with the receivings grant.
     * @param array<int, string> $locations the person's locations (locations())
     */
    public function at_locations(int $receiving_id, array $locations): bool
    {
        $at = array_map('intval', array_column($this->db->select('SELECT DISTINCT item_location FROM {receivings_items} WHERE receiving_id = :id', ['id' => $receiving_id]), 'item_location'));

        return $at === [] || array_intersect($at, array_keys($locations)) !== [];
    }

    /**
     * The Edit dialog's employees (Employee::get_all: not deleted, by last name), plus the receiving's own employee if
     * that one was deleted since (so the dialog never quietly puts the first employee in its place)
     * @return array<int, string>
     */
    public function employees(int $keep): array
    {
        $out = [];
        // not Radiance support (#124, core/Support), unless it is the receiving's own ($keep, below)
        foreach ($this->db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.deleted = 0' . \Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.last_name COLLATE NOCASE, e.person_id') as $row) {
            $out[(int) $row['person_id']] = $row['first_name'] . ' ' . $row['last_name'];
        }
        if (!isset($out[$keep]) && $this->db->value('SELECT 1 FROM {employees} WHERE person_id = :id', ['id' => $keep]) !== null) {
            $out = [$keep => $this->person_name($keep)] + $out;
        }

        return $out;
    }

    public function employee_exists(int $person_id): bool
    {
        return $this->db->value('SELECT 1 FROM {employees} WHERE person_id = :id', ['id' => $person_id]) !== null;
    }

    public function supplier_exists(int $person_id): bool
    {
        return $this->db->value('SELECT 1 FROM {suppliers} WHERE person_id = :id', ['id' => $person_id]) !== null;
    }

    /**
     * Attribute::get_link_values($item, 'receiving_id', $receiving_id, SHOW_IN_RECEIVINGS): the item's attribute values
     * shown in receivings, the item's own (no receiving yet) or those copied onto a saved receiving
     * @return array{values: string, dates: string}
     */
    public function attribute_values(int $item_id, ?int $receiving_id, string $dateformat): array
    {
        $rows = $this->db->select(
            "SELECT v.attribute_value, v.attribute_date FROM {attribute_links} l
             JOIN {attribute_values} v ON v.attribute_id = l.attribute_id
             JOIN {attribute_definitions} d ON d.definition_id = l.definition_id
             WHERE d.definition_type <> 'GROUP' AND d.deleted = 0 AND l.item_id = :item
               AND " . ($receiving_id === null ? 'l.sale_id IS NULL AND l.receiving_id IS NULL' : 'l.receiving_id = :receiving') . '
               AND (d.definition_flags & ' . self::SHOW_IN_RECEIVINGS . ') <> 0 ORDER BY l.rowid',
            ['item' => $item_id] + ($receiving_id === null ? [] : ['receiving' => $receiving_id])
        );
        $values = [];
        $dates = [];
        foreach ($rows as $row) {
            if ($row['attribute_value'] !== null) {
                $values[] = (string) $row['attribute_value'];
            }
            if ($row['attribute_date'] !== null && ($date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $row['attribute_date'], 0, 10))) !== false) {
                $dates[] = $date->format($dateformat);
            }
        }

        return ['values' => implode(', ', $values), 'dates' => implode(', ', $dates)];
    }

    /**
     * What Receiving::save() writes besides the engine's rows, inside the same transaction: the item's attribute links
     * copied onto the receiving for each line (Attribute::copy_attribute_links), and the notices with the people who
     * get them (Notice::save + sync_persons_with_notice), in the same transaction, so a
     * failed receiving never sends its notices: they are all or nothing with the receiving.
     * @param list<array{item_id: int}> $saved the engine's $saved
     * @param list<array{stock_location: int, title: string, message: string, acknowledgeable: int, acknowledgement_type: string}> $notices
     */
    public function after_save(int $receiving_id, array $saved, array $notices, string $now): void
    {
        $this->db->transaction(function (object $db) use ($receiving_id, $saved, $notices, $now): void {
            foreach ($saved as $line) {
                $db->exec(
                    'INSERT INTO {attribute_links} (item_id, definition_id, attribute_id, receiving_id)
                     SELECT item_id, definition_id, attribute_id, :receiving FROM {attribute_links}
                     WHERE item_id = :item AND sale_id IS NULL AND receiving_id IS NULL',
                    ['receiving' => $receiving_id, 'item' => (int) $line['item_id']]
                );
            }
            foreach ($notices as $notice) {
                // with its place (#207, Notice_links): the receipt of this receiving
                $notice_id = $db->insert('notices', [
                    'category' => 'UPDATE',
                    'title' => $notice['title'],
                    'message' => $notice['message'],
                    'stock_location' => $notice['stock_location'],
                    'acknowledgeable' => $notice['acknowledgeable'],
                    'acknowledgement_type' => $notice['acknowledgement_type'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ] + Notice_links::target('receivings/receipt', $receiving_id));
                $people = $this->people_at($notice['stock_location']);
                foreach ($people as $person_id) {
                    $db->insert('notice_persons', ['notice_id' => $notice_id, 'person_id' => $person_id]);
                }
                // live: the board and the Notice badge of these people update at once (core/Events, #31)
                \Radiance\Events::emit_with_badges($db, $people, 'notice', ['notice_id' => $notice_id, 'title' => \Radiance\Events::plain($notice['title']), 'new' => true], $now);
                // the phone alert (#175): the branch's people, not the one who received; one per receiving on a phone
                $title = \Radiance\Events::plain($notice['title']);
                \Radiance\Push::add($db, array_diff($people, [(int) ($_SESSION['rpos_person_id'] ?? 0)]), 'notice', static fn (string $l): array => [\Radiance\Lang::in($l, 'rpos_push', 'rpos_push_notice_title'), $title],
                    '', 'notice-recv-' . $receiving_id, $now);
            }
            // the activity log (#97): what came in, and the costs and SRPs it changed
            \Radiance\Activity::log($db, 'receiving.completed', 'receivings', $receiving_id, 'RECV ' . $receiving_id . ' · ' . count($saved) . (count($saved) === 1 ? ' line' : ' lines'), null, ['lines' => array_map(static fn (array $l): array => array_map(static fn ($v) => $v instanceof \Radiance\Pos\Num ? $v->text() : $v, $l), $saved)]);
        });
    }

    /**
     * Employee::get_employees_with_access_to_location (C-036): a sales or items permission on that location; -1 = on
     * any location
     * @return list<int>
     */
    public function people_at(int $location_id): array
    {
        $rows = $this->db->select(
            // only people who are there: a shop's grants can name a person gone from people (an orphan in old records),
            // and a notice for them breaks the receiving's transaction (notice_persons -> people, #56)
            'SELECT g.person_id FROM {grants} g JOIN {permissions} perm ON g.permission_id = perm.permission_id'
            . ' JOIN {stock_locations} sl ON perm.location_id = sl.location_id'
            . ' JOIN {people} pp ON pp.person_id = g.person_id'
            // an archived location's people (#123: their grants are kept, for its reports) are not its staff any more
            . " WHERE perm.module_id IN ('sales', 'items') AND sl.deleted = 0" . ($location_id !== -1 ? ' AND sl.location_id = :loc' : '')
            . ' GROUP BY g.person_id ORDER BY g.person_id',
            $location_id !== -1 ? ['loc' => $location_id] : []
        );

        return array_map(static fn (array $r): int => (int) $r['person_id'], $rows);
    }

    /**
     * The Edit dialog saved (Receivings::save): the receiving's date, supplier, employee, comment and reference, in one
     * transaction, with the activity log's row (the fields that changed, before and after; a new date also in its
     * summary, "date <before> → <after>"). Its stock movements ("RECV n") keep the time the stock came in (#199): a new
     * date never backdates the stock (until 2026-11-01 it moved their trans_date too, silently).
     * @param array{receiving_time: string, supplier_id: ?int, employee_id: int, comment: string, reference: ?string} $data
     */
    public function update(int $receiving_id, array $data): void
    {
        $this->db->transaction(function (object $db) use ($receiving_id, $data): void {
            $before = $this->receiving($receiving_id);
            $db->update('receivings', $data, 'receiving_id = :id', ['id' => $receiving_id]);
            [$was, $now_is] = \Radiance\Activity::changed($before, $data, array_keys($data));
            $summary = 'RECV ' . $receiving_id . (array_key_exists('receiving_time', $was) ? ' · date ' . $was['receiving_time'] . ' → ' . $now_is['receiving_time'] : '');
            \Radiance\Activity::log($db, 'receiving.changed', 'receivings', $receiving_id, $summary, $was, $now_is);
        });
    }

    /**
     * When the receiving was made (#199, the date lock's start): its first stock movement ("RECV n", which no edit
     * moves), else its own date; null when there is no such receiving
     */
    public function made_at(int $receiving_id): ?string
    {
        // by the receiving's items (the inventory's item index), never a scan of the whole stock history
        $first = $this->db->value(
            'SELECT MIN(trans_date) FROM {inventory} WHERE trans_items IN (SELECT item_id FROM {receivings_items} WHERE receiving_id = :id) AND trans_comment = :comment',
            ['id' => $receiving_id, 'comment' => 'RECV ' . $receiving_id]
        );
        if ($first !== null && (string) $first !== '') {
            return (string) $first;
        }
        $own = $this->db->value('SELECT receiving_time FROM {receivings} WHERE receiving_id = :id', ['id' => $receiving_id]);

        return $own === null ? null : (string) $own;
    }

    /**
     * Receiving::delete_list (update_inventory): each line's stock goes back out with a "Deleting receiving n" movement,
     * then the lines and the receiving are removed (their attribute links go with them), all in one transaction. What
     * goes back out is what came in (packs x pack size, or the quantity with no pack, never times a pack
     * of 0, so such a line's stock goes back too). No "keep the stock" switch in the address is
     * offered. The item prices the receiving set stay. A receiving filled from an order to a supplier
     * (modules/orders) no longer counts as received there: the order is partly received, or open / sent, again.
     * @param list<int> $receiving_ids
     * @return int receivings deleted
     */
    public function delete(array $receiving_ids, int $employee_id, string $now): int
    {
        return $this->db->transaction(function (object $db) use ($receiving_ids, $employee_id, $now): int {
            $done = 0;
            foreach ($receiving_ids as $receiving_id) {
                if ($db->value('SELECT 1 FROM {receivings} WHERE receiving_id = :id', ['id' => $receiving_id]) === null) {
                    continue;
                }
                foreach ($db->select('SELECT * FROM {receivings_items} WHERE receiving_id = :id ORDER BY item_id, line', ['id' => $receiving_id]) as $item) {
                    $quantity = Schema::num('receivings_items', 'quantity_purchased', $item['quantity_purchased']);
                    $pack = Schema::num('receivings_items', 'receiving_quantity', $item['receiving_quantity']);
                    $change = ($pack->is_zero() ? $quantity : $quantity->mul($pack))->neg();
                    $db->insert('inventory', [
                        'trans_date' => $now,
                        'trans_items' => (int) $item['item_id'],
                        'trans_user' => $employee_id,
                        'trans_comment' => 'Deleting receiving ' . $receiving_id,
                        'trans_location' => (int) $item['item_location'],
                        'trans_inventory' => Schema::store('inventory', 'trans_inventory', $change),
                    ]);
                    $old = $db->value('SELECT quantity FROM {item_quantities} WHERE item_id = :item AND location_id = :loc', ['item' => (int) $item['item_id'], 'loc' => (int) $item['item_location']]);
                    $new = Schema::num('item_quantities', 'quantity', $old)->add($change);
                    if ($old === null) {
                        $db->insert('item_quantities', ['item_id' => (int) $item['item_id'], 'location_id' => (int) $item['item_location'], 'quantity' => Schema::store('item_quantities', 'quantity', $new)]);
                    } else {
                        $db->exec('UPDATE {item_quantities} SET quantity = :q WHERE item_id = :item AND location_id = :loc', ['q' => Schema::store('item_quantities', 'quantity', $new), 'item' => (int) $item['item_id'], 'loc' => (int) $item['item_location']]);
                    }
                }
                // the activity log (#97) keeps what the deleted receiving was: its row and its lines
                \Radiance\Activity::log($db, 'receiving.deleted', 'receivings', $receiving_id, 'RECV ' . $receiving_id, ['receiving' => $this->receiving($receiving_id), 'lines' => $db->select('SELECT * FROM {receivings_items} WHERE receiving_id = :id ORDER BY line', ['id' => $receiving_id])], null, $employee_id);
                $db->exec('DELETE FROM {receivings_items} WHERE receiving_id = :id', ['id' => $receiving_id]);
                $db->exec('DELETE FROM {receivings} WHERE receiving_id = :id', ['id' => $receiving_id]);
                (new Order_store($db))->forget_receiving($receiving_id, $now);
                $done++;
            }

            return $done;
        });
    }
}
