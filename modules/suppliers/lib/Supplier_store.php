<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_store.php';

/**
 * The supplier writes (RadOSPOS models/Supplier.php): the person and the supplier row in one Db::transaction(), and the
 * soft delete (deleted = 1; the row stays for the items, receivings and expenses that point at it).
 */
final class Supplier_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Supplier::get_info: the supplier with its person, or null */
    public function supplier(int $person_id): ?array
    {
        return $this->db->row('SELECT s.*, p.* FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.person_id = :id', ['id' => $person_id]);
    }

    /** Another supplier (deleted ones too: the unique key covers them) holds this account number */
    public function account_taken(string $account_number, ?int $person_id): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {suppliers} WHERE account_number = :a' . ($person_id !== null ? ' AND person_id != :id' : ''),
            ['a' => $account_number] + ($person_id !== null ? ['id' => $person_id] : [])
        ) > 0;
    }

    /**
     * Supplier::save_supplier: $person_id null (or not a supplier) adds one
     * @return int the supplier's person id
     */
    public function save(?int $person_id, array $person, array $supplier): int
    {
        return $this->db->transaction(function (object $db) use ($person_id, $person, $supplier): int {
            if ($person_id !== null && $this->supplier($person_id) === null) {
                $person_id = null;
            }
            $new = $person_id === null;
            $person_id = People_store::save($db, $person_id, $person);
            if ($new) {
                $db->insert('suppliers', ['person_id' => $person_id] + $supplier + ['deleted' => 0]);
            } else {
                $db->update('suppliers', $supplier, 'person_id = :id', ['id' => $person_id]);
            }

            return $person_id;
        });
    }

    /** Supplier::delete_list: every ticked supplier marked deleted, in one transaction */
    public function delete(array $person_ids): int
    {
        if ($person_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($person_ids): int {
            $done = 0;
            foreach ($person_ids as $id) {
                $done += $db->exec('UPDATE {suppliers} SET deleted = 1 WHERE person_id = :id', ['id' => (int) $id]);
            }

            return $done;
        });
    }
}
