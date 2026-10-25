<?php
namespace Radiance\Pos;

/**
 * Every cancel or delete of a sale, recorded (#86; migration 0010, rpos_voids): when, who, and the sale's machine. A
 * sale that had a machine invoice number gets the machine's next VOID number, its own series that refers to the
 * invoice it voids (RMO 24-2023 Annex F: "Void, cancel, refund and return documents must be with Serial No. ...
 * different from the SN series of SI/OR"). The BIR forms then count a void on the day it was voided; a void from before
 * this record existed stays a void of the day the sale was rung (Bir_sales).
 *
 * Runs inside the cancel's own transaction (SaveRows). Only the shop's SQLite file has the table: the money engine's
 * MemoryStore (the golden master) records nothing, and a file without migration 0010 (the minutes of a release before
 * tools/migrate.php runs) only logs it, so a void never fails for its record.
 */
final class Voids
{
    /** @var array<int, bool> per connection: the shop file has migration 0010 */
    private static array $ready = [];

    /** Whether this shop file has the machines' tables (migration 0010) */
    public static function ready(object $db): bool
    {
        $key = spl_object_id($db->pdo());
        if (!isset(self::$ready[$key])) {
            self::$ready[$key] = $db->driver() === 'sqlite'
                && $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n", ['n' => trim(\Db::table('rpos_voids'), '`')]) !== null;
        }

        return self::$ready[$key];
    }

    /**
     * Record that $sale_id is being canceled by $voided_by at $now (call it before its status changes). A sale already
     * canceled records nothing.
     */
    public static function record(Store $store, int $sale_id, int $voided_by, string $now): void
    {
        if (!$store instanceof SqliteStore) {
            return;
        }
        $db = $store->db();
        if (!self::ready($db)) {
            error_log('radiance-pos: the void of sale ' . $sale_id . ' is not recorded: this shop file has no rpos_voids yet (tools/migrate.php)');

            return;
        }
        $status = $db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]);
        if ($status === null || (int) $status === SaveRows::CANCELED) {
            return;
        }
        // the invoice it voids: the sale's latest machine number, unless a void already took it
        $entry = $db->row(
            "SELECT e.entry_id, e.machine_id FROM {rpos_machine_sales} e
             WHERE e.sale_id = :id AND e.kind = 'sale' AND NOT EXISTS (SELECT 1 FROM {rpos_voids} v WHERE v.entry_id = e.entry_id)
             ORDER BY e.entry_id DESC LIMIT 1",
            ['id' => $sale_id]
        );
        $row = ['sale_id' => $sale_id, 'was_status' => (int) $status, 'voided_at' => $now, 'voided_by' => $voided_by, 'machine_id' => null, 'entry_id' => null, 'number' => null];
        if ($entry === null && (int) $status === SaveRows::COMPLETED) {
            // a completed return (or a sale rung before its machine) keeps the machine it was numbered on, unnumbered
            $row['machine_id'] = ($m = $db->value('SELECT machine_id FROM {rpos_machine_sales} WHERE sale_id = :id ORDER BY entry_id DESC LIMIT 1', ['id' => $sale_id])) !== null ? (int) $m : null;
        }
        try {
            if ($entry !== null && (int) $status === SaveRows::COMPLETED) {
                $machine = (int) $entry['machine_id'];
                $number = (int) $db->value('SELECT last_void FROM {rpos_machines} WHERE machine_id = :m', ['m' => $machine]) + 1;
                $db->exec('UPDATE {rpos_machines} SET last_void = :n, updated_at = :now WHERE machine_id = :m', ['n' => $number, 'now' => $now, 'm' => $machine]);
                $row = ['machine_id' => $machine, 'entry_id' => (int) $entry['entry_id'], 'number' => $number] + $row;
            }
            $db->insert('rpos_voids', $row);
        } catch (\PDOException $e) {
            // a void number already taken (it cannot be, inside BEGIN IMMEDIATE): the cancel is undone, never doubled
            throw new StoreError('radiance-pos: the void of sale ' . $sale_id . ' was not recorded: ' . $e->getMessage(), 0, $e);
        }
    }
}
