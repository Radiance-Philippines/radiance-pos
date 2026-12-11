<?php
namespace Radiance\Pos;

/**
 * Every cancel or delete of a sale, recorded (#86; migration 0010, rpos_voids): when, who, and the sale's machine. A
 * sale that had a machine invoice number gets the machine's next VOID number, its own series that refers to the
 * invoice it voids (RMO 24-2023 Annex F: "Void, cancel, refund and return documents must be with Serial No. ...
 * different from the SN series of SI/OR"). The BIR forms then count a void on the day it was voided; a void from before
 * this record existed stays a void of the day the sale was rung (Bir_sales).
 *
 * The void of a completed sale has its reason (#97, migration 0014: reason_code, one of REASONS, and the text typed;
 * the text is required for "other"). A void recorded before that, or the cancel of something that was no invoice yet (a
 * suspended sale, a quote, a work order discarded at the register), has none (NULL). A void is final: the file refuses
 * to change or remove a row (0014's triggers), and there is no restore.
 *
 * Runs inside the cancel's own transaction (SaveRows). Only the shop's SQLite file has the table: the money engine's
 * MemoryStore (the golden master) records nothing, and a file without migration 0010 (the minutes of a release before
 * tools/migrate.php runs) only logs it, so a void never fails for its record.
 */
final class Voids
{
    /** Why a completed sale is voided (Daily Sales > the sale > Void), in the order the dialog offers them */
    public const REASONS = ['wrong_item', 'wrong_price', 'wrong_customer', 'customer_cancelled', 'duplicate', 'other'];
    /** the reason that needs its text */
    public const OTHER = 'other';
    /** the longest reason text kept */
    public const TEXT_MAX = 255;

    /** @var \WeakMap<\PDO, bool>|null per connection: the shop file has migration 0010 (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $ready = null;
    /** @var \WeakMap<\PDO, bool>|null per connection: the shop file has migration 0014's reason columns (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $reasons = null;

    /** Whether this shop file has the machines' tables (migration 0010) */
    public static function ready(object $db): bool
    {
        self::$ready ??= new \WeakMap();
        $key = $db->pdo();
        if (!isset(self::$ready[$key])) {
            self::$ready[$key] = $db->driver() === 'sqlite'
                && $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n", ['n' => trim(\Db::table('rpos_voids'), '`')]) !== null;
        }

        return self::$ready[$key];
    }

    /** Whether this shop file keeps the void's reason (migration 0014) */
    public static function has_reasons(object $db): bool
    {
        self::$reasons ??= new \WeakMap();
        $key = $db->pdo();
        if (!isset(self::$reasons[$key])) {
            self::$reasons[$key] = self::ready($db) && in_array('reason_code', array_column($db->select('PRAGMA table_info(' . \Db::table('rpos_voids') . ')'), 'name'), true);
        }

        return self::$reasons[$key];
    }

    /**
     * A reason as posted, checked: [code, text, error language key or null]. The code must be one of REASONS; the text
     * (one line, at most TEXT_MAX characters, never cut) is required for "other".
     * @return array{0: string, 1: string, 2: ?string}
     */
    public static function reason(mixed $code, mixed $text): array
    {
        $code = is_string($code) ? trim($code) : '';
        $text = is_string($text) ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';
        if (!in_array($code, self::REASONS, true)) {
            return [$code, $text, 'rpos_void_reason_required'];
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            return [$code, $text, 'rpos_void_reason_too_long'];
        }
        if ($code === self::OTHER && $text === '') {
            return [$code, $text, 'rpos_void_reason_text_required'];
        }

        return [$code, $text, null];
    }

    /**
     * Record that $sale_id is being canceled by $voided_by at $now (call it before its status changes), with its reason
     * (['code' => ..., 'text' => ...], checked by reason(); null: none). A sale already canceled records nothing.
     * Returns the row recorded (void_id, number ...), or null when nothing was.
     * @param array{code: string, text: string}|null $reason
     */
    public static function record(Store $store, int $sale_id, int $voided_by, string $now, ?array $reason = null): ?array
    {
        if (!$store instanceof SqliteStore) {
            return null;
        }
        $db = $store->db();
        if (!self::ready($db)) {
            error_log('radiance-pos: the void of sale ' . $sale_id . ' is not recorded: this shop file has no rpos_voids yet (tools/migrate.php)');

            return null;
        }
        $status = $db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $sale_id]);
        if ($status === null || (int) $status === SaveRows::CANCELED) {
            return null;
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
        if ($reason !== null && self::has_reasons($db)) {
            $row['reason_code'] = (string) $reason['code'];
            $row['reason_text'] = mb_substr((string) ($reason['text'] ?? ''), 0, self::TEXT_MAX);
        } elseif ($reason !== null) {
            error_log('radiance-pos: the reason of the void of sale ' . $sale_id . ' is not recorded: this shop file has no reason columns yet (tools/migrate.php)');
        }
        try {
            if ($entry !== null && (int) $status === SaveRows::COMPLETED) {
                $machine = (int) $entry['machine_id'];
                $number = (int) $db->value('SELECT last_void FROM {rpos_machines} WHERE machine_id = :m', ['m' => $machine]) + 1;
                $db->exec('UPDATE {rpos_machines} SET last_void = :n, updated_at = :now WHERE machine_id = :m', ['n' => $number, 'now' => $now, 'm' => $machine]);
                $row = ['machine_id' => $machine, 'entry_id' => (int) $entry['entry_id'], 'number' => $number] + $row;
            }
            $row['void_id'] = $db->insert('rpos_voids', $row);
        } catch (\PDOException $e) {
            // a void number already taken (it cannot be, inside BEGIN IMMEDIATE): the cancel is undone, never doubled
            throw new StoreError('radiance-pos: the void of sale ' . $sale_id . ' was not recorded: ' . $e->getMessage(), 0, $e);
        }

        return $row;
    }

    /**
     * The latest void of a sale with what its document prints: void_id, number (the machine's VOID number, null
     * without a machine), voided_at, voided_by and their name, the reason (code and text; null code: a void recorded
     * before #97), was_status, the machine (name, MIN, serial no.) and the invoice number it voids (entry_number);
     * null when the sale has no recorded void
     * @param object $db modules/db Db
     */
    public static function latest(object $db, int $sale_id): ?array
    {
        if (!self::ready($db)) {
            return null;
        }
        $reasons = self::has_reasons($db) ? 'v.reason_code, v.reason_text' : 'NULL AS reason_code, \'\' AS reason_text';
        $row = $db->row(
            'SELECT v.void_id, v.sale_id, v.was_status, v.voided_at, v.voided_by, v.machine_id, v.number, ' . $reasons . ',
                    p.first_name, p.last_name, m.name AS machine_name, m.min AS machine_min, m.serial_no AS machine_serial, e.number AS entry_number
             FROM {rpos_voids} v
             LEFT JOIN {people} p ON p.person_id = v.voided_by
             LEFT JOIN {rpos_machines} m ON m.machine_id = v.machine_id
             LEFT JOIN {rpos_machine_sales} e ON e.entry_id = v.entry_id
             WHERE v.sale_id = :id ORDER BY v.void_id DESC LIMIT 1',
            ['id' => $sale_id]
        );
        if ($row === null) {
            return null;
        }
        foreach (['void_id', 'sale_id', 'was_status', 'voided_by'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        foreach (['machine_id', 'number', 'entry_number'] as $key) {
            $row[$key] = $row[$key] !== null ? (int) $row[$key] : null;
        }
        $row['reason_code'] = $row['reason_code'] !== null ? (string) $row['reason_code'] : null;
        $row['reason_text'] = (string) $row['reason_text'];
        $row['voided_by_name'] = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));

        return $row;
    }
}
