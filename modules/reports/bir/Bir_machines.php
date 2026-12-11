<?php
require_once __DIR__ . '/Bir_period.php';
require_once __DIR__ . '/Bir_sales.php';

use Radiance\Pos\MachineCounter;
use Radiance\Pos\SaveRows;
use Radiance\Pos\StoreError;
use Radiance\Pos\Voids;

/**
 * The shop's BIR machines (#86, owner 2026-10-25: "do all that" to "Build per-machine invoice numbers, persistent
 * counters and a Z that closes the day?"; migration 0010). A machine is one registered terminal: its name, its stock
 * location, the MIN, serial number and PTU BIR issued for it, and its counters, which only ever move forward inside a
 * transaction (BEGIN IMMEDIATE):
 *   - the invoice number: each completed sale, invoice or completed work order rung on the machine takes the next one
 *     (RMO 24-2023 Annex F: "minimum six-digit running SN, padded with zero"; printed with 9 digits, 000000123);
 *   - the return number and the void number: their own series (Annex F: "Void, cancel, refund and return documents
 *     must be with Serial No. ... different from the SN series of SI/OR", and "reflect the reference number of the
 *     SI/OR being adjusted");
 *   - the accumulated grand total: each invoice's gross (Bir_sales) is added once, when it is numbered; a return adds
 *     nothing (it is a deduction, "Less Return", of its own day), a void takes nothing away (it is a deduction too);
 *     past 9,999,999,999.99 it starts again from 0 and the reset counter steps;
 *   - the Z-counter: each Z-Reading closed (Bir_page::close_z).
 * Each number keeps the invoice's BIR figures as they were when it was issued (rpos_machine_sales), so the machine's
 * readings never change when a sale is edited, re-saved or its customer's SC/PWD code changes later. A shop without a
 * machine has none of this: its readings are worked out from the sales history (Bir_sales), as before.
 * Needs modules/db Db. Unit-tested: tests/BirMachinesTest.php.
 */
final class Bir_machines
{
    public const SALE = 'sale';
    public const RETURN = 'return';
    /** the invoice, return and void numbers are printed with this many digits */
    public const DIGITS = 9;
    /** the longest name, MIN, serial number and PTU number the form takes */
    public const MAX = ['name' => 60, 'min' => 40, 'serial_no' => 60, 'ptu_no' => 60];

    public function __construct(private object $db)
    {
    }

    /** Whether this shop file has the machines' tables (migration 0010) */
    public static function ready(object $db): bool
    {
        return Voids::ready($db);
    }

    /** "000000123" */
    public static function number(int $n): string
    {
        return str_pad((string) $n, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** The grand total after adding $centavos: [total, reset counter] (12 digits, 2 of them decimals; then from 0 again) */
    public static function add_to_total(int $total, int $reset, int $centavos): array
    {
        $total += $centavos;
        while ($total >= Bir_sales::GRAND_TOTAL_LIMIT) {
            $total -= Bir_sales::GRAND_TOTAL_LIMIT;
            $reset++;
        }

        return [$total, $reset];
    }

    // =========================================================================================================
    // The machines (Settings > Tax)
    // =========================================================================================================

    /**
     * The machines by name, with the stock location's name; $removed: the removed ones too (their readings stay)
     * @return array<int, array<string, mixed>>
     */
    public function all(bool $removed = false): array
    {
        if (!self::ready($this->db)) {
            return [];
        }
        $out = [];
        foreach ($this->db->select(
            'SELECT m.*, l.location_name FROM {rpos_machines} m LEFT JOIN {stock_locations} l ON l.location_id = m.location_id'
            . ($removed ? '' : ' WHERE m.deleted = 0') . ' ORDER BY m.deleted, m.name COLLATE NOCASE, m.machine_id'
        ) as $row) {
            $out[(int) $row['machine_id']] = self::shape($row);
        }

        return $out;
    }

    /** One machine (a removed one too), or null */
    public function get(int $machine_id): ?array
    {
        if (!self::ready($this->db)) {
            return null;
        }
        $row = $this->db->row('SELECT m.*, l.location_name FROM {rpos_machines} m LEFT JOIN {stock_locations} l ON l.location_id = m.location_id WHERE m.machine_id = :id', ['id' => $machine_id]);

        return $row === null ? null : self::shape($row);
    }

    /** How many machines the shop has (not removed) */
    public function count(): int
    {
        return self::ready($this->db) ? (int) $this->db->value('SELECT COUNT(*) FROM {rpos_machines} WHERE deleted = 0') : 0;
    }

    private static function shape(array $row): array
    {
        foreach (['machine_id', 'last_invoice', 'last_return', 'last_void', 'grand_total', 'reset_count', 'z_count', 'deleted'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['location_id'] = $row['location_id'] !== null ? (int) $row['location_id'] : null;
        $row['location_name'] = (string) ($row['location_name'] ?? '');
        $row['issued'] = $row['last_invoice'] > 0 || $row['last_return'] > 0 || $row['last_void'] > 0;

        return $row;
    }

    /**
     * The machine form as posted, checked: the values to save and the errors (field => [language key, arguments]).
     * The name is required and one per shop; the stock location one of the shop's; a MIN another machine has is
     * refused; the PTU date is a real date. A machine that has issued a number keeps its MIN and serial number once
     * they are set (another MIN is another machine: add it, and remove this one); an empty one can still be filled in.
     * @param array<int, string> $locations the shop's stock locations (id => name)
     * @param callable(string, string): bool $taken another machine (not removed) has this name / MIN
     */
    public static function parse(array $post, array $locations, ?array $existing, callable $taken): array
    {
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim(str_replace(["\r", "\n"], ' ', $post[$key])) : '';
        $values = [];
        $errors = [];
        foreach (self::MAX as $field => $max) {
            $values[$field] = $text($field);
            if (mb_strlen($values[$field]) > $max) {
                $errors[$field] = ['rpos_bir_machine_too_long', [(string) $max]];
            }
        }
        if ($values['name'] === '') {
            $errors['name'] = ['rpos_bir_machine_name_required', []];
        } elseif (!isset($errors['name']) && $taken('name', $values['name'])) {
            $errors['name'] = ['rpos_bir_machine_name_taken', []];
        }
        if ($values['min'] !== '' && !isset($errors['min']) && $taken('min', $values['min'])) {
            $errors['min'] = ['rpos_bir_machine_min_taken', []];
        }
        $location = $text('location_id');
        if ($location === '' || !ctype_digit($location) || !isset($locations[(int) $location])) {
            $errors['location_id'] = ['rpos_bir_machine_location_required', []];
        }
        $values['location_id'] = ctype_digit($location) ? (int) $location : null;
        $ptu_date = $text('ptu_date');
        if ($ptu_date !== '' && Bir_period::day($ptu_date) === null) {
            $errors['ptu_date'] = ['rpos_bir_bad_date', []];
        }
        $values['ptu_date'] = $ptu_date;
        if ($existing !== null && $existing['issued']) {
            foreach (['min', 'serial_no'] as $field) {
                if ((string) $existing[$field] !== '' && $values[$field] !== (string) $existing[$field]) {
                    $errors[$field] = ['rpos_bir_machine_fixed', []];
                }
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /** Another machine (not removed, not $except) already has this name / MIN */
    public function taken(string $field, string $value, ?int $except): bool
    {
        if (!in_array($field, ['name', 'min'], true)) {
            return false;
        }

        return $this->db->value('SELECT 1 FROM {rpos_machines} WHERE deleted = 0 AND `' . $field . '` = :v COLLATE NOCASE AND machine_id <> :id LIMIT 1',
            ['v' => $value, 'id' => $except ?? 0]) !== null;
    }

    /** Add a machine ($machine_id null) or change one: never its counters; returns its id */
    public function save(?int $machine_id, array $values, string $now): int
    {
        $row = array_intersect_key($values, array_flip(['name', 'location_id', 'min', 'serial_no', 'ptu_no', 'ptu_date']));

        return (int) $this->db->transaction(function (object $db) use ($machine_id, $row, $now): int {
            if ($machine_id === null) {
                $id = $db->insert('rpos_machines', $row + ['created_at' => $now, 'updated_at' => $now]);
                \Radiance\Activity::log($db, 'machine.saved', 'rpos_machines', $id, $row['name'] . ' (new) · MIN ' . $row['min'], null, $row);

                return $id;
            }
            $before = $this->get($machine_id);
            $db->update('rpos_machines', $row + ['updated_at' => $now], 'machine_id = :id AND deleted = 0', ['id' => $machine_id]);
            \Radiance\Activity::log($db, 'machine.saved', 'rpos_machines', $machine_id, $row['name'] . ' · MIN ' . $row['min'], ...\Radiance\Activity::changed($before, $row, array_keys($row)));

            return $machine_id;
        });
    }

    /** Remove a machine: it is only marked removed (its numbers, sales and readings stay) and no device uses it any more */
    public function remove(int $machine_id, int $by, string $now): void
    {
        \Radiance\Activity::log($this->db, 'machine.removed', 'rpos_machines', $machine_id, (string) ($this->get($machine_id)['name'] ?? ''), null, null, $by);
        $this->db->exec('UPDATE {rpos_machines} SET deleted = 1, deleted_at = :now, deleted_by = :by, device_token = NULL, updated_at = :now WHERE machine_id = :id AND deleted = 0',
            ['now' => $now, 'by' => $by, 'id' => $machine_id]);
    }

    // =========================================================================================================
    // The device (Bir_device)
    // =========================================================================================================

    /** "Use on this device": a new device token for the machine (the device that had it before no longer has it) */
    public function pair(int $machine_id, int $by, string $now): ?string
    {
        $token = bin2hex(random_bytes(16));
        $done = $this->db->exec('UPDATE {rpos_machines} SET device_token = :t, device_set_at = :now, device_set_by = :by, updated_at = :now WHERE machine_id = :id AND deleted = 0',
            ['t' => $token, 'now' => $now, 'by' => $by, 'id' => $machine_id]);
        if ($done === 1) {
            \Radiance\Activity::log($this->db, 'machine.device_set', 'rpos_machines', $machine_id, (string) ($this->get($machine_id)['name'] ?? ''), null, null, $by);
        }

        return $done === 1 ? $token : null;
    }

    /** "Stop using": no device uses the machine */
    public function unpair(int $machine_id, string $now): void
    {
        $this->db->exec('UPDATE {rpos_machines} SET device_token = NULL, updated_at = :now WHERE machine_id = :id', ['now' => $now, 'id' => $machine_id]);
        \Radiance\Activity::log($this->db, 'machine.device_cleared', 'rpos_machines', $machine_id, (string) ($this->get($machine_id)['name'] ?? ''));
    }

    /** The machine (not removed) whose device holds this token, or null */
    public function by_token(int $machine_id, string $token): ?array
    {
        $machine = $this->get($machine_id);
        if ($machine === null || $machine['deleted'] === 1 || $machine['device_token'] === null || !hash_equals((string) $machine['device_token'], $token)) {
            return null;
        }

        return $machine;
    }

    // =========================================================================================================
    // A sale's number (the receipts)
    // =========================================================================================================

    /**
     * What a receipt prints for a sale rung on a machine: the machine (name, MIN, serial no., PTU) and the sale's
     * document ("Invoice No. 000000123", "Return No. 000000004 · Invoice No. 000000120"), or null when the sale has
     * no machine number
     */
    public function receipt(int $sale_id): ?array
    {
        if (!self::ready($this->db)) {
            return null;
        }
        $entry = $this->db->row(
            'SELECT e.*, m.name, m.min, m.serial_no, m.ptu_no, m.ptu_date FROM {rpos_machine_sales} e JOIN {rpos_machines} m ON m.machine_id = e.machine_id
             WHERE e.sale_id = :id ORDER BY e.entry_id DESC LIMIT 1',
            ['id' => $sale_id]
        );
        if ($entry === null) {
            return null;
        }
        // BIR's own words, in English in both languages (DECISIONS Q21)
        $label = $entry['kind'] === self::RETURN ? 'Return No.' : 'Invoice No.';
        $value = self::number((int) $entry['number']);
        if ($entry['kind'] === self::RETURN && $entry['ref_sale_id'] !== null) {
            $value .= ' · ' . $this->reference((int) $entry['ref_sale_id']);
        }

        return [
            'machine_id' => (int) $entry['machine_id'], 'name' => (string) $entry['name'], 'min' => (string) $entry['min'],
            'serial_no' => (string) $entry['serial_no'], 'ptu_no' => (string) $entry['ptu_no'], 'ptu_date' => (string) $entry['ptu_date'],
            'kind' => (string) $entry['kind'], 'number' => (int) $entry['number'], 'label' => $label, 'value' => $value, 'text' => $label . ' ' . $value,
        ];
    }

    /** The document a return or a void refers to: the sale's invoice number when it had one, else "POS n" */
    public function reference(int $sale_id): string
    {
        $number = $this->db->value("SELECT number FROM {rpos_machine_sales} WHERE sale_id = :id AND kind = 'sale' ORDER BY entry_id DESC LIMIT 1", ['id' => $sale_id]);

        return $number !== null ? 'Invoice No. ' . self::number((int) $number) : 'POS ' . $sale_id;
    }

    // =========================================================================================================
    // What the readings read (Bir_page)
    // =========================================================================================================

    /**
     * The machine's documents issued from $from up to (not including) $to ('Y-m-d H:i:s'), oldest first, as
     * Bir_sales sales (day_row's input): each invoice a SALE and each return a RETURN with the figures it was issued
     * with, each void a VOIDED that takes back its invoice's; 'seq' is the machine's own number, 'id' the sale's
     * @return list<array<string, mixed>>
     */
    public function events(int $machine_id, string $from, string $to): array
    {
        $entries = $this->db->select(
            'SELECT e.*, s.sale_status, p.first_name, p.last_name FROM {rpos_machine_sales} e JOIN {sales} s ON s.sale_id = e.sale_id LEFT JOIN {people} p ON p.person_id = e.employee_id
             WHERE e.machine_id = :m AND e.numbered_at >= :from AND e.numbered_at < :to ORDER BY e.entry_id',
            ['m' => $machine_id, 'from' => $from, 'to' => $to]
        );
        $voids = $this->db->select(
            'SELECT v.void_id, v.number AS void_number, v.voided_at, v.voided_by, e.*, p.first_name, p.last_name FROM {rpos_voids} v
             JOIN {rpos_machine_sales} e ON e.entry_id = v.entry_id LEFT JOIN {people} p ON p.person_id = v.voided_by
             WHERE v.machine_id = :m AND v.number IS NOT NULL AND v.voided_at >= :from AND v.voided_at < :to ORDER BY v.void_id',
            ['m' => $machine_id, 'from' => $from, 'to' => $to]
        );

        return $this->merge($entries, $voids);
    }

    /**
     * Everything since the machine's last Z: its documents, its counters now and the previous Z's, the reading's
     * times; null for a machine that does not exist
     */
    public function open(int $machine_id, string $now): ?array
    {
        $machine = $this->get($machine_id);
        if ($machine === null) {
            return null;
        }
        $prev = $this->last_z($machine_id);
        $after = ['invoice' => (int) ($prev['end_invoice'] ?? 0), 'return' => (int) ($prev['end_return'] ?? 0), 'void' => (int) ($prev['end_void'] ?? 0), 'void_id' => (int) ($prev['end_void_id'] ?? 0)];
        $entries = $this->db->select(
            "SELECT e.*, s.sale_status, p.first_name, p.last_name FROM {rpos_machine_sales} e JOIN {sales} s ON s.sale_id = e.sale_id LEFT JOIN {people} p ON p.person_id = e.employee_id
             WHERE e.machine_id = :m AND ((e.kind = 'sale' AND e.number > :ai) OR (e.kind = 'return' AND e.number > :ar)) ORDER BY e.entry_id",
            ['m' => $machine_id, 'ai' => $after['invoice'], 'ar' => $after['return']]
        );
        $voids = $this->db->select(
            'SELECT v.void_id, v.number AS void_number, v.voided_at, v.voided_by, e.*, p.first_name, p.last_name FROM {rpos_voids} v
             JOIN {rpos_machine_sales} e ON e.entry_id = v.entry_id LEFT JOIN {people} p ON p.person_id = v.voided_by
             WHERE v.machine_id = :m AND v.number IS NOT NULL AND v.void_id > :av ORDER BY v.void_id',
            ['m' => $machine_id, 'av' => $after['void_id']]
        );
        $first = $prev === null ? $this->db->value('SELECT MIN(numbered_at) FROM {rpos_machine_sales} WHERE machine_id = :m', ['m' => $machine_id]) : null;
        $last_void_id = (int) ($this->db->value('SELECT MAX(void_id) FROM {rpos_voids} WHERE machine_id = :m AND number IS NOT NULL', ['m' => $machine_id]) ?? 0);
        $range = static fn (int $after, int $last): ?int => $last > $after ? $after + 1 : null;

        return [
            'machine' => $machine,
            'prev' => $prev,
            'z' => $machine['z_count'] + 1,
            'from' => $prev !== null ? (string) $prev['to_time'] : (string) ($first ?? $machine['created_at']),
            'to' => $now,
            'events' => $this->merge($entries, $voids),
            'beg_invoice' => $range($after['invoice'], $machine['last_invoice']), 'end_invoice' => $machine['last_invoice'],
            'beg_return' => $range($after['return'], $machine['last_return']), 'end_return' => $machine['last_return'],
            'beg_void' => $range($after['void'], $machine['last_void']), 'end_void' => $machine['last_void'],
            'end_void_id' => max($after['void_id'], $last_void_id),
            'beg_total' => (int) ($prev['end_total'] ?? 0), 'beg_reset' => (int) ($prev['end_reset'] ?? 0),
            'end_total' => $machine['grand_total'], 'end_reset' => $machine['reset_count'],
        ];
    }

    /**
     * Entries and voids as Bir_sales sales, oldest first, each with the ordinary part of its discounts (#99,
     * rpos_machine_discounts: a special sale's discount on the lines its code did not cover; 0 without a row)
     */
    private function merge(array $entries, array $voids): array
    {
        $ordinary = [];
        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['entry_id'], array_merge($entries, $voids))));
        if ($ids !== [] && \Radiance\Pos\SqliteStore::coverage_ready($this->db)) {
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($this->db->select('SELECT entry_id, odisc_ex, odisc_vat FROM {rpos_machine_discounts} WHERE entry_id IN (' . implode(', ', $chunk) . ')') as $row) {
                    $ordinary[(int) $row['entry_id']] = ['odisc_ex' => (int) $row['odisc_ex'], 'odisc_vat' => (int) $row['odisc_vat']];
                }
            }
        }
        $none = ['odisc_ex' => 0, 'odisc_vat' => 0];
        $out = [];
        foreach ($entries as $e) {
            $out[] = self::figure($e, $e['kind'] === self::RETURN ? Bir_sales::RETURN : Bir_sales::SALE, (int) $e['number'], (string) $e['numbered_at'], (int) $e['employee_id'])
                + ['canceled' => (int) $e['sale_status'] === SaveRows::CANCELED] + ($ordinary[(int) $e['entry_id']] ?? $none);
        }
        foreach ($voids as $v) {
            $out[] = self::figure($v, Bir_sales::VOIDED, (int) $v['void_number'], (string) $v['voided_at'], (int) $v['voided_by'])
                + ['canceled' => true, 'invoice' => (int) $v['number']] + ($ordinary[(int) $v['entry_id']] ?? $none);
        }
        usort($out, static fn (array $a, array $b): int => [$a['time'], $a['kind'] === Bir_sales::VOIDED, $a['seq']] <=> [$b['time'], $b['kind'] === Bir_sales::VOIDED, $b['seq']]);

        return $out;
    }

    private static function figure(array $row, string $kind, int $seq, string $time, int $employee): array
    {
        $out = ['id' => (int) $row['sale_id'], 'seq' => $seq, 'kind' => $kind, 'time' => $time, 'day' => substr($time, 0, 10),
            'number' => self::number($seq), 'employee_id' => $employee, 'cashier' => trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')),
            'code' => (string) $row['code'], 'added' => (int) $row['added'], 'total_after' => (int) $row['grand_total'], 'reset_after' => (int) $row['reset_count'],
            'entry_kind' => (string) $row['kind']];
        foreach (['gross', 'vat', 'disc_vat', 'exempt_vat', 'disc_ex', 'vatable', 'exempt', 'zero', 'amount', 'net'] as $key) {
            $out[$key] = (int) $row[$key];
        }

        return $out;
    }

    /** The grand total and reset counter after the machine's last invoice before $time: [total, reset] ([0, 0]: none) */
    public function totals_before(int $machine_id, string $time): array
    {
        $row = $this->db->row("SELECT grand_total, reset_count FROM {rpos_machine_sales} WHERE machine_id = :m AND kind = 'sale' AND numbered_at < :t ORDER BY number DESC LIMIT 1",
            ['m' => $machine_id, 't' => $time]);

        return $row === null ? [0, 0] : [(int) $row['grand_total'], (int) $row['reset_count']];
    }

    /** How many of the machine's Z-Readings were closed before $time */
    public function zs_before(int $machine_id, string $time): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM {rpos_z_readings} WHERE machine_id = :m AND to_time < :t', ['m' => $machine_id, 't' => $time]);
    }

    /** The day the shop's first machine numbered an invoice ('Y-m-d'), or null: the days before it are worked out */
    public function first_day(): ?string
    {
        if (!self::ready($this->db)) {
            return null;
        }
        $first = $this->db->value('SELECT MIN(numbered_at) FROM {rpos_machine_sales}');

        return $first !== null ? substr((string) $first, 0, 10) : null;
    }

    // =========================================================================================================
    // Closed Z-Readings
    // =========================================================================================================

    public function last_z(int $machine_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_z_readings} WHERE machine_id = :m ORDER BY z_counter DESC LIMIT 1', ['m' => $machine_id]);
    }

    /** One closed Z-Reading with its figures (JSON read back), or null */
    public function z(int $z_id): ?array
    {
        $row = self::ready($this->db) ? $this->db->row('SELECT z.*, p.first_name, p.last_name FROM {rpos_z_readings} z LEFT JOIN {people} p ON p.person_id = z.closed_by WHERE z.z_id = :id', ['id' => $z_id]) : null;
        if ($row === null) {
            return null;
        }
        $row['figures'] = json_decode((string) $row['figures'], true) ?: [];

        return $row;
    }

    /**
     * The machine's closed Z-Readings, the latest first (at most $limit), with each one's sales for the day
     * @return list<array<string, mixed>>
     */
    public function zs(int $machine_id, int $limit = 366): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT z.z_id, z.z_counter, z.from_time, z.to_time, z.beg_invoice, z.end_invoice, z.beg_total, z.end_total, z.beg_reset, z.end_reset, p.first_name, p.last_name
             FROM {rpos_z_readings} z LEFT JOIN {people} p ON p.person_id = z.closed_by WHERE z.machine_id = :m ORDER BY z.z_counter DESC LIMIT ' . max(1, $limit),
            ['m' => $machine_id]
        ) as $row) {
            $row['closed_by'] = trim($row['first_name'] . ' ' . $row['last_name']);
            $row['sales'] = ((int) $row['end_reset'] - (int) $row['beg_reset']) * Bir_sales::GRAND_TOTAL_LIMIT + (int) $row['end_total'] - (int) $row['beg_total'];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * A closed Z is being printed: true when it was printed before (this print is a REPRINT, Annex F), else its first
     * print is noted now. The Z-counter never moves for a reprint.
     */
    public function printed(int $z_id, string $now): bool
    {
        return $this->db->exec('UPDATE {rpos_z_readings} SET printed_at = :now WHERE z_id = :id AND printed_at IS NULL', ['now' => $now, 'id' => $z_id]) === 0;
    }

    /**
     * Store a Z-Reading closed now and step the machine's Z-counter (inside the close's transaction, Bir_page). $open
     * is open() read in the same transaction; $figures the reading as printed.
     */
    public function store_z(array $open, int $by, string $now, array $figures): int
    {
        $machine_id = (int) $open['machine']['machine_id'];
        $z = (int) $open['z'];
        $id = $this->db->insert('rpos_z_readings', [
            'machine_id' => $machine_id, 'z_counter' => $z, 'from_time' => $open['from'], 'to_time' => $now,
            'beg_invoice' => $open['beg_invoice'], 'end_invoice' => $open['end_invoice'], 'beg_return' => $open['beg_return'], 'end_return' => $open['end_return'],
            'beg_void' => $open['beg_void'], 'end_void' => $open['end_void'], 'end_void_id' => $open['end_void_id'],
            'beg_total' => $open['beg_total'], 'beg_reset' => $open['beg_reset'], 'end_total' => $open['end_total'], 'end_reset' => $open['end_reset'],
            'closed_by' => $by, 'closed_at' => $now,
            'figures' => (string) json_encode($figures, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
        $this->db->exec('UPDATE {rpos_machines} SET z_count = :z, updated_at = :now WHERE machine_id = :m AND z_count = :before',
            ['z' => $z, 'now' => $now, 'm' => $machine_id, 'before' => $z - 1]);

        return $id;
    }
}

/**
 * The register's device's machine (MachineCounter, called from SaveRows::save's transaction): a completed sale takes
 * its number here. One that has a number keeps it (an edit, a re-save) and is not added to the grand total again,
 * unless a void took that number: completed again (Restore), it is issued anew, with a new number.
 */
final class Bir_counter implements MachineCounter
{
    private ?int $return_of = null;

    public function __construct(private object $db, private int $machine_id)
    {
    }

    public function machine_id(): int
    {
        return $this->machine_id;
    }

    public function returning(?int $sale_id): void
    {
        $this->return_of = $sale_id;
    }

    public function saved(int $sale_id, int $status, int $sale_type, string $now): void
    {
        $return_of = $this->return_of;
        $this->return_of = null;
        $kind = match ($sale_type) {
            SaveRows::SALE_TYPE_POS, SaveRows::SALE_TYPE_INVOICE, SaveRows::SALE_TYPE_WORK_ORDER => Bir_machines::SALE,
            SaveRows::SALE_TYPE_RETURN => Bir_machines::RETURN,
            default => null,
        };
        if ($status !== SaveRows::COMPLETED || $kind === null) {
            return; // suspended sales, quotes and work orders not yet completed take no number
        }
        try {
            $numbered = $this->db->value('SELECT 1 FROM {rpos_machine_sales} e WHERE e.sale_id = :id AND NOT EXISTS (SELECT 1 FROM {rpos_voids} v WHERE v.entry_id = e.entry_id) LIMIT 1', ['id' => $sale_id]);
            if ($numbered !== null) {
                return;
            }
            $machine = $this->db->row('SELECT * FROM {rpos_machines} WHERE machine_id = :id AND deleted = 0', ['id' => $this->machine_id]);
            if ($machine === null) {
                return; // removed meanwhile: saved without a number, as on a device without a machine
            }
            // the machine numbers only what its own branch sells (Aikido: another branch's sale took this machine's
            // number and totals): a line from another stock location saves nothing
            if ($machine['location_id'] !== null && $this->db->value('SELECT 1 FROM {sales_items} WHERE sale_id = :id AND item_location <> :l LIMIT 1',
                ['id' => $sale_id, 'l' => (int) $machine['location_id']]) !== null) {
                throw new StoreError('radiance-pos: machine ' . $this->machine_id . ' numbers only its own branch\'s sales; sale ' . $sale_id . ' has another branch\'s lines');
            }
            // the sale's figures as Bir_sales works them out, with the shop's settings as they are now
            $config = [];
            foreach ($this->db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
                $config[(string) $row['key']] = (string) $row['value'];
            }
            $f = (new Bir_sales($this->db, $config))->by_ids([$sale_id])[$sale_id] ?? [];
            $figure = static fn (string $key): int => (int) ($f[$key] ?? 0);
            // a sale's gross is never below 0 on a shelf; the grand total only ever grows
            $added = $kind === Bir_machines::SALE ? max(0, $figure('gross')) : 0;
            $column = $kind === Bir_machines::SALE ? 'last_invoice' : 'last_return';
            $number = (int) $machine[$column] + 1;
            [$total, $reset] = Bir_machines::add_to_total((int) $machine['grand_total'], (int) $machine['reset_count'], $added);
            $this->db->exec('UPDATE {rpos_machines} SET `' . $column . '` = :n, grand_total = :t, reset_count = :r, updated_at = :now WHERE machine_id = :id',
                ['n' => $number, 't' => $total, 'r' => $reset, 'now' => $now, 'id' => $this->machine_id]);
            $entry = $this->db->insert('rpos_machine_sales', [
                'machine_id' => $this->machine_id, 'sale_id' => $sale_id, 'kind' => $kind, 'number' => $number,
                'ref_sale_id' => $kind === Bir_machines::RETURN ? $return_of : null,
                'employee_id' => $figure('employee_id'), 'numbered_at' => $now,
                'added' => $added, 'grand_total' => $total, 'reset_count' => $reset,
                'gross' => $figure('gross'), 'vat' => $figure('vat'), 'disc_vat' => $figure('disc_vat'), 'exempt_vat' => $figure('exempt_vat'),
                'disc_ex' => $figure('disc_ex'), 'vatable' => $figure('vatable'), 'exempt' => $figure('exempt'), 'zero' => $figure('zero'),
                'amount' => $figure('amount'), 'net' => $figure('net'), 'code' => (string) ($f['code'] ?? ''),
            ]);
            // a special sale's discount on the lines its code did not cover (#99): kept beside it, an ordinary discount in E-1
            if ($figure('odisc_ex') !== 0 || $figure('odisc_vat') !== 0) {
                $this->db->insert('rpos_machine_discounts', ['entry_id' => $entry, 'odisc_ex' => $figure('odisc_ex'), 'odisc_vat' => $figure('odisc_vat')]);
            }
        } catch (\PDOException $e) {
            // a number taken twice cannot happen inside BEGIN IMMEDIATE; if the file refuses it, the sale is not saved
            throw new StoreError('radiance-pos: machine ' . $this->machine_id . ' could not number sale ' . $sale_id . ': ' . $e->getMessage(), 0, $e);
        }
    }
}
