<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_store.php';

/**
 * The supplier writes (RadOSPOS models/Supplier.php): the person and the supplier row in one Db::transaction(), and the
 * soft delete (deleted = 1; the row stays for the items, receivings and expenses that point at it). The supplier's BIR
 * details (#74) are radiance-pos's own table (rpos_bir_suppliers, migrations/0006), written in the same transaction
 * and read with the supplier as bir_* fields.
 */
final class Supplier_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Supplier::get_info: the supplier with its person (and its BIR details as bir_*), or null */
    public function supplier(int $person_id): ?array
    {
        return $this->db->row(
            "SELECT s.*, p.*, COALESCE(b.payee_type, '') AS bir_payee_type, COALESCE(b.vat_status, '') AS bir_vat_status, COALESCE(b.atc, '') AS bir_atc,
                    COALESCE(b.registered_name, '') AS bir_registered_name, COALESCE(b.registered_address, '') AS bir_registered_address, COALESCE(b.zip, '') AS bir_zip
             FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id LEFT JOIN {rpos_bir_suppliers} b ON b.person_id = s.person_id
             WHERE s.person_id = :id",
            ['id' => $person_id]
        );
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
     * Supplier::save_supplier: $person_id null (or not a supplier) adds one; $bir (Supplier_rules: null = not posted)
     * replaces the supplier's BIR details
     * @return int the supplier's person id
     */
    public function save(?int $person_id, array $person, array $supplier, ?array $bir = null): int
    {
        return $this->db->transaction(function (object $db) use ($person_id, $person, $supplier, $bir): int {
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
            if ($bir !== null) {
                $db->exec(
                    'INSERT INTO {rpos_bir_suppliers} (person_id, payee_type, vat_status, atc, registered_name, registered_address, zip)
                     VALUES (:id, :payee_type, :vat_status, :atc, :registered_name, :registered_address, :zip)
                     ON CONFLICT (person_id) DO UPDATE SET payee_type = excluded.payee_type, vat_status = excluded.vat_status, atc = excluded.atc,
                        registered_name = excluded.registered_name, registered_address = excluded.registered_address, zip = excluded.zip',
                    ['id' => $person_id] + $bir
                );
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
