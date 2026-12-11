<?php
/**
 * What is kept of the closed days for the BIR history (owner, 2026-10-25: "sge", #118; migrations/0020): each closed
 * day's share of the accumulated grand total and of the Z-counter, per stock location (Bir_sales::day_figures), so a
 * reading adds up a few hundred kept rows instead of reading every sale since the shop opened.
 *
 * - A closed day is a day before today (the shop's): today is never kept. Days after the last kept one are worked out
 *   when a reading needs them; a day that changed since (rpos_bir_dirty, marked by the file's own triggers in the same
 *   transaction as the change) is worked out again.
 * - The VAT exemptions also depend on the settings, the tax tables, the items' taxes and the customers' codes
 *   (Bir_sales::exemption_inputs): when those differ from the ones the kept days were worked out with, every day is
 *   worked out again.
 * - A day is keyed by the first ten characters of its times ("Y-m-d H:i:s", as every sale and void is written). A time
 *   in another shape would make that key differ from accumulated_scan()'s comparison, so then nothing is kept and every
 *   reading reads the whole history, as before (logged once).
 * - Writes take the lock briefly (the days are worked out before, outside it); a reading that cannot write (busy,
 *   read-only) still answers, from the whole history.
 * Unit-tested: tests/BirDaysTest.php (every day against accumulated_scan()).
 */
final class Bir_days
{
    /** A sale's or void's time as the app writes it (Y-m-d H:i:s) */
    public const TIME_GLOB = '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9][0-9]:[0-9][0-9]:[0-9][0-9]';

    /** @var \WeakMap<\PDO, bool>|null per connection (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
    private static ?\WeakMap $ready = null;

    /** @param object $db modules/db Db */
    public function __construct(private object $db, private Bir_sales $sales, private string $today)
    {
    }

    /** The file has migrations/0020's tables */
    public static function ready(object $db): bool
    {
        self::$ready ??= new \WeakMap();
        $key = $db->pdo();
        if (!isset(self::$ready[$key])) {
            self::$ready[$key] = $db->driver() === 'sqlite'
                && (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN (:a, :b, :c)",
                    ['a' => trim(\Db::sql('{rpos_bir_days}'), '`'), 'b' => trim(\Db::sql('{rpos_bir_meta}'), '`'), 'c' => trim(\Db::sql('{rpos_bir_dirty}'), '`')]) === 3;
        }

        return self::$ready[$key];
    }

    /**
     * Bir_sales::accumulated(): [grand total, Z-counter] of the days before $from ('Y-m-d'), at $location (null: the whole
     * shop); null when nothing can be kept (a time Bir_days cannot key: the caller reads the whole history)
     * @return array{0: int, 1: int}|null
     */
    public function accumulated(string $from, ?int $location): ?array
    {
        foreach ([$from, $this->today] as $day) {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }
        }
        $cut = min($from, $this->today);
        if (!$this->bring_up_to($cut)) {
            return null;
        }
        $params = ['cut' => $cut];
        $at = '';
        if ($location !== null) {
            $at = ' AND location = :location';
            $params['location'] = $location;
        }
        $total = (int) $this->db->value('SELECT COALESCE(SUM(base + added + exemption), 0) FROM {rpos_bir_days} WHERE day < :cut' . $at, $params);
        $z = (int) $this->db->value('SELECT COUNT(DISTINCT day) FROM {rpos_bir_days} WHERE day < :cut AND z = 1' . $at, $params);
        // the days from today (or a future $from) on: read from the sales, as they are now
        if ($from > $cut) {
            $days = [];
            foreach ($this->sales->day_figures($cut . ' 00:00:00', $from . ' 00:00:00') as $row) {
                if ($location !== null && $row['location'] !== $location) {
                    continue;
                }
                $total += $row['base'] + $row['added'] + $row['exemption'];
                if ($row['z'] === 1) {
                    $days[$row['day']] = true;
                }
            }
            $z += count($days);
        }

        return [$total, $z];
    }

    /** Keep every closed day before $cut: false when the days cannot be kept (the caller reads the whole history) */
    private function bring_up_to(string $cut): bool
    {
        $meta = array_column($this->db->select('SELECT `key`, `value` FROM {rpos_bir_meta}'), 'value', 'key');
        if (($meta['off'] ?? '') !== '') {
            return false;
        }
        $inputs = $this->sales->exemption_inputs();
        $through = ($meta['inputs'] ?? null) === $inputs ? (string) ($meta['through'] ?? '') : '';
        $dirty = array_column($this->db->select('SELECT day, n FROM {rpos_bir_dirty} WHERE day < :cut', ['cut' => $cut]), 'n', 'day');
        // the days after the last kept one, up to the day before $cut
        $lo = $through === '' ? '' : (new DateTimeImmutable($through))->modify('+1 day')->format('Y-m-d');
        $range = $lo < $cut;
        $again = array_values(array_filter(array_map('strval', array_keys($dirty)), static fn (string $day): bool => $through !== '' && $day < $lo));
        if (!$range && $again === [] && $through !== '' && ($meta['inputs'] ?? null) === $inputs) {
            return true;
        }
        $rows = [];
        $spans = [];
        if ($range) {
            $spans[] = [$lo === '' ? '' : $lo . ' 00:00:00', $cut . ' 00:00:00'];
        }
        foreach ($again as $day) {
            $spans[] = [$day, $day . '~'];   // every time that starts with the day (the times are Y-m-d H:i:s)
        }
        foreach ($spans as [$from, $to]) {
            if (!$this->keyable($from, $to)) {
                $this->off('a sale or void time in ' . $from . '..' . $to . ' is not Y-m-d H:i:s');

                return false;
            }
            $rows += $this->sales->day_figures($from, $to);
        }
        try {
            $this->db->transaction(function (object $db) use ($rows, $range, $lo, $cut, $again, $dirty, $through, $inputs): void {
                if ($through === '') {
                    $db->exec('DELETE FROM {rpos_bir_days}');
                } else {
                    if ($range) {
                        $db->exec('DELETE FROM {rpos_bir_days} WHERE day >= :lo AND day < :cut', ['lo' => $lo, 'cut' => $cut]);
                    }
                    foreach ($again as $day) {
                        $db->exec('DELETE FROM {rpos_bir_days} WHERE day = :day', ['day' => $day]);
                    }
                }
                foreach ($rows as $row) {
                    $db->exec('INSERT INTO {rpos_bir_days} (day, location, base, added, exemption, z) VALUES (:day, :location, :base, :added, :exemption, :z)', $row);
                }
                $kept = max($through, (new DateTimeImmutable($cut))->modify('-1 day')->format('Y-m-d'));
                foreach (['through' => $range ? $kept : $through, 'inputs' => $inputs] as $key => $value) {
                    $db->exec('INSERT INTO {rpos_bir_meta} (`key`, `value`) VALUES (:k, :v) ON CONFLICT (`key`) DO UPDATE SET `value` = excluded.`value`', ['k' => $key, 'v' => $value]);
                }
                // a mark made after it was read (a sale saved meanwhile) stays: that day is worked out again next time
                foreach ($dirty as $day => $n) {
                    $db->exec('DELETE FROM {rpos_bir_dirty} WHERE day = :day AND n = :n', ['day' => (string) $day, 'n' => (int) $n]);
                }
            });
        } catch (\Throwable $e) {
            error_log('radiance-pos BIR days: not kept this time (' . $e->getMessage() . ')');

            return false;
        }

        return true;
    }

    /** Every sale and void time in [$from, $to) has the Y-m-d H:i:s shape the day key needs */
    private function keyable(string $from, string $to): bool
    {
        $glob = "'" . self::TIME_GLOB . "'";

        return $this->db->value('SELECT 1 FROM {sales} WHERE sale_time >= :lo AND sale_time < :hi AND sale_time NOT GLOB ' . $glob . ' LIMIT 1', ['lo' => $from, 'hi' => $to]) === null
            && $this->db->value('SELECT 1 FROM {rpos_voids} WHERE voided_at >= :lo AND voided_at < :hi AND voided_at NOT GLOB ' . $glob . ' LIMIT 1', ['lo' => $from, 'hi' => $to]) === null;
    }

    private function off(string $why): void
    {
        error_log('radiance-pos BIR days: not kept, every reading reads the whole history: ' . $why);
        try {
            $this->db->exec("INSERT INTO {rpos_bir_meta} (`key`, `value`) VALUES ('off', :why) ON CONFLICT (`key`) DO UPDATE SET `value` = excluded.`value`", ['why' => $why]);
        } catch (\Throwable $e) {
            // a read-only file: the next reading finds out again
        }
    }
}
