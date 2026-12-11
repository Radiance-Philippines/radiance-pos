<?php
namespace Radiance\Sync;

/**
 * A device's batch of its own log entries (POST <slug>/sync/push; radiance-pos-apps docs/SYNC.md sections 8 and 9):
 * applied exactly once, in one transaction, after its hash chain and every entry are checked.
 *
 * - Exactly once: rpos_devices.applied_seq is the device's last entry applied; an entry at or below it is skipped (a
 *   batch sent twice changes nothing; its last entry's hash must still be the one applied).
 * - The chain: each entry's hash = hex(sha256(prev "\n" seq "\n" hlc "\n" tbl "\n" op "\n" pk "\n" data "\n" cols "\n"
 *   delta)), prev the device's previous entry's (64 zeros before its first), its seq above the one before. A break: 409
 *   "chain", nothing applied, the device's problem and the activity log say so.
 * - Each entry checked (check()): a table a device may write, a new generated id inside the device's block, history
 *   (Tables::INSERT_ONLY) written only where it is the device's own (or changed in a sale still suspended), no change of a
 *   key's columns, no unknown column; and made by a person who signed in on this device (the body's "people": each
 *   person's token, good when the entry was made) who holds a grant for that table (Tables::WRITE_MODULES).
 * - At most MAX entries a batch: the write lock is never held long (the device sends the rest in the next one).
 * - Applied with rpos_sync_ctx set to the device (this file's triggers log it as the device's, with its clock, for the
 *   other devices to pull), by Apply's rules; a change that lost to a later one is kept (rpos_sync_conflicts) and logged.
 * - Then every completed sale the batch brought is worked out again by the server's engine (Recheck): the sale stays as
 *   it was issued, a difference is recorded.
 * - And every completed return it brought (a Return, or a minus line in a sale) is noted as a return without a receipt
 *   or reason (core/Pos/Returns::from_device, #350): logged and told to the owner, never refused.
 */
final class Push
{
    public const MAX = 200;
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    /** An entry's clock this far ahead of the server's is noted (not refused): 10 minutes, in the hlc's units (ms x 1000) */
    public const AHEAD = 600 * 1000000;

    /** The hash of an entry after $prev */
    public static function hash(string $prev, array $e): string
    {
        return hash('sha256', $prev . "\n" . $e['seq'] . "\n" . $e['hlc'] . "\n" . $e['tbl'] . "\n" . $e['op'] . "\n" . $e['pk'] . "\n" . $e['data'] . "\n" . $e['cols'] . "\n" . $e['delta']);
    }

    /**
     * The entries of a request body, each with its fields typed (its "person": 0 when it names none), or null when the
     * body is not a batch
     * @return list<array{seq: int, hlc: int, tbl: string, op: string, pk: string, data: string, cols: string, delta: string, hash: string, person: int}>|null
     */
    public static function entries(mixed $body): ?array
    {
        if (!is_array($body) || !is_array($body['ops'] ?? null) || !array_is_list($body['ops']) || count($body['ops']) > self::MAX) {
            return null;
        }
        $out = [];
        foreach ($body['ops'] as $e) {
            if (!is_array($e) || !is_int($e['seq'] ?? null) || $e['seq'] <= 0 || !is_int($e['hlc'] ?? null) || !in_array($e['op'] ?? null, ['I', 'U', 'D'], true)
                || !is_string($e['tbl'] ?? null) || preg_match('/^[a-z0-9_]{1,64}$/D', $e['tbl']) !== 1
                || !is_string($e['hash'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $e['hash']) !== 1) {
                return null;
            }
            foreach (['pk', 'data', 'cols', 'delta'] as $field) {
                if (!is_string($e[$field] ?? null)) {
                    return null;
                }
            }
            $person = $e['person'] ?? 0;
            if (!is_int($person) || $person < 0) {
                return null;
            }
            $out[] = ['seq' => $e['seq'], 'hlc' => $e['hlc'], 'tbl' => $e['tbl'], 'op' => $e['op'], 'pk' => $e['pk'], 'data' => $e['data'], 'cols' => $e['cols'], 'delta' => $e['delta'], 'hash' => $e['hash'], 'person' => $person];
        }

        return $out;
    }

    /**
     * The body's people: person_id => their token on this device ({} when it names none), or null when it isn't that
     * @return array<int, string>|null
     */
    public static function people(mixed $body): ?array
    {
        $people = is_array($body) ? ($body['people'] ?? []) : null;
        if (!is_array($people) || count($people) > self::MAX) {
            return null;
        }
        $out = [];
        foreach ($people as $id => $token) {
            if (!is_string($token) || preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id) !== 1) {
                return null;
            }
            $out[(int) $id] = $token;
        }

        return $out;
    }

    /**
     * The batch applied: [status, answer]. 200 {applied_seq, applied_hash, checks}; 409 {error: chain|refused, seq, about}
     * @param list<array<string, mixed>> $entries
     * @param array<int, string> $people the body's people: person_id => token
     */
    public static function run(object $db, array $device, array $entries, array $people, int $now): array
    {
        $device_id = (int) $device['device_id'];
        $sales = [];
        $returns = [];
        $conflicts = [];
        $ahead = false;
        try {
            $done = $db->transaction(static function (object $db) use ($device_id, $entries, $people, $now, &$sales, &$returns, &$conflicts, &$ahead): array {
                $mark = $db->row('SELECT applied_seq, applied_hash FROM {rpos_devices} WHERE device_id = :id', ['id' => $device_id]);
                $applied = (int) $mark['applied_seq'];
                $seq = $applied;
                $prev = (string) $mark['applied_hash'];
                $new = [];
                foreach ($entries as $e) {
                    if ($e['seq'] <= $applied && $new === []) {
                        // sent before: the last one applied must still be the one it was
                        if ($e['seq'] === $applied && !hash_equals($prev, $e['hash'])) {
                            throw new ChainBroken($e['seq']);
                        }
                        continue;
                    }
                    if ($e['seq'] <= $seq || !hash_equals(self::hash($prev, $e), $e['hash'])) {
                        throw new ChainBroken($e['seq']);
                    }
                    $prev = $e['hash'];
                    $seq = $e['seq'];
                    $new[] = $e;
                }
                $grants = [];
                foreach ($new as $e) {
                    try {
                        self::check($db, $device_id, $e);
                        self::made_by($db, $device_id, $e, $people, $grants, $now);
                    } catch (Refused $r) {
                        throw new EntryRefused($e['seq'], $r->word, $r->about);
                    }
                    if ($e['hlc'] > $now * 1000000 + self::AHEAD) {
                        $ahead = true;
                    }
                    $e['hlc'] = self::stamp($e['hlc'], $now);
                    $db->exec('INSERT OR REPLACE INTO {rpos_sync_ctx} (id, origin, origin_seq, hlc) VALUES (1, :o, :s, :h)', ['o' => $device_id, 's' => $e['seq'], 'h' => $e['hlc']]);
                    try {
                        foreach (Apply::entry($db, $e, $device_id) as $lost) {
                            $conflicts[] = $lost + ['tbl' => $e['tbl'], 'pk' => $e['pk'], 'lost_hlc' => $e['hlc']];
                        }
                    } catch (Refused $r) {
                        throw new EntryRefused($e['seq'], $r->word, $r->about);
                    } catch (\PDOException $x) {
                        throw new EntryRefused($e['seq'], 'database', self::reason($x));
                    }
                    if ($e['tbl'] === 'sales' && $e['op'] !== 'D') {
                        $sales[self::first_key($e['pk'])] = true;
                    }
                    // #350: a sale's lines may come in a later batch than its row; either one looks at it as a return
                    if (($e['tbl'] === 'sales' || $e['tbl'] === 'sales_items') && $e['op'] !== 'D') {
                        $returns[self::first_key($e['pk'])] = true;
                    }
                }
                $db->exec('DELETE FROM {rpos_sync_ctx}');
                $at = date('Y-m-d H:i:s', $now);
                foreach ($conflicts as $c) {
                    $db->exec('INSERT INTO {rpos_sync_conflicts} (tbl, pk, col, kept_hlc, kept_origin, lost_hlc, lost_origin, lost_value, at) VALUES (:t, :pk, :c, :kh, :ko, :lh, :lo, :v, :at)', [
                        't' => $c['tbl'], 'pk' => $c['pk'], 'c' => $c['col'], 'kh' => $c['kept_hlc'], 'ko' => $c['kept_origin'], 'lh' => $c['lost_hlc'],
                        'lo' => $device_id, 'v' => json_encode($c['lost_value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'at' => $at,
                    ]);
                    \Radiance\Activity::log($db, 'sync.conflict', $c['tbl'], $c['pk'], $c['col'] . ' · device ' . $device_id . ' · ' . mb_substr((string) json_encode($c['lost_value'], JSON_UNESCAPED_UNICODE), 0, 80) . ' lost to a later change', null, null, 0);
                }
                if ($ahead) {
                    \Radiance\Activity::log($db, 'sync.clock_ahead', 'rpos_devices', (string) $device_id, 'device ' . $device_id . ' · its clock is ahead of the server\'s', null, null, 0);
                }
                $db->exec("UPDATE {rpos_devices} SET applied_seq = :s, applied_hash = :h, last_push_at = :at, last_error = '', last_error_at = NULL WHERE device_id = :id", [
                    's' => $seq, 'h' => $prev, 'at' => $at, 'id' => $device_id,
                ]);

                return ['applied_seq' => $seq, 'applied_hash' => $prev, 'applied' => count($new)];
            });
        } catch (ChainBroken $b) {
            $db->transaction(static function (object $db) use ($device_id, $b, $now): void {
                Devices::problem($db, $device_id, 'chain: entry ' . $b->seq, $now);
                \Radiance\Activity::log($db, 'sync.chain_broken', 'rpos_devices', (string) $device_id, 'device ' . $device_id . ' · its log does not follow on at entry ' . $b->seq . ': nothing applied', null, null, 0);
            });

            return [409, ['error' => 'chain', 'seq' => $b->seq]];
        } catch (EntryRefused $r) {
            $db->transaction(static function (object $db) use ($device_id, $r, $now): void {
                Devices::problem($db, $device_id, 'entry ' . $r->seq . ': ' . $r->word . ($r->about !== '' ? ' (' . $r->about . ')' : ''), $now);
                \Radiance\Activity::log($db, 'sync.refused', 'rpos_devices', (string) $device_id, 'device ' . $device_id . ' · entry ' . $r->seq . ' refused: ' . $r->word . ($r->about !== '' ? ' (' . mb_substr($r->about, 0, 200) . ')' : ''), null, null, 0);
            });

            return [409, ['error' => 'refused', 'seq' => $r->seq, 'reason' => $r->word, 'about' => $r->about]];
        }

        $checks = [];
        foreach (array_keys($sales) as $sale_id) {
            $result = Recheck::record($db, (int) $sale_id, $device_id, $now);
            if ($result !== null) {
                $checks[] = ['sale_id' => (int) $sale_id, 'status' => $result];
            }
        }
        // #350: a completed return the batch brought is kept as it came (the apps send no receipt or reason yet), logged and
        // told to the owner; never refused, so nothing is held on the device (docs/RETURNS.md)
        foreach (array_keys($returns) as $sale_id) {
            \Radiance\Pos\Returns::from_device($db, (int) $sale_id, $device_id, date('Y-m-d H:i:s', $now));
        }

        return [200, ['applied_seq' => $done['applied_seq'], 'applied_hash' => $done['applied_hash'], 'applied' => $done['applied'], 'checks' => $checks]];
    }

    /**
     * What the server checks again in a device's entry before it is applied (SYNC.md section 9); throws Refused
     * @param array<string, mixed> $e
     */
    public static function check(object $db, int $device_id, array $e): void
    {
        $table = (string) $e['tbl'];
        if (!Tables::synced($table)) {
            throw new Refused('table', $table);
        }
        $shape = Apply::shape($db, $table);
        $key = json_decode($e['pk'], true);
        if (!is_array($key) || !array_is_list($key) || count($key) !== count($shape['pk'])) {
            throw new Refused('key', $table);
        }
        // the engine's document counters are the one part of the settings a device writes (the larger number wins)
        $counter = $table === 'app_config' && $e['op'] !== 'D' && in_array($key[0] ?? null, Tables::COUNTER_KEYS, true);
        if (in_array($table, Tables::ONLINE_ONLY, true) && !$counter) {
            throw new Refused('online_only', $table . ($table === 'app_config' ? ' ' . json_encode($key[0] ?? null) : ''));
        }
        $first = $key[0] ?? null;
        // an employee's own person row is changed online only (DESIGN §8: people and permissions)
        if ($table === 'people' && $e['op'] !== 'I' && $db->value('SELECT 1 FROM {employees} WHERE person_id = :p', ['p' => $first]) !== null) {
            throw new Refused('online_only', 'people ' . json_encode($first));
        }
        // a change of a key's columns would move the row under another key: never from a device
        if ($e['op'] === 'U' && array_intersect(explode(',', (string) $e['cols']), $shape['pk']) !== []) {
            throw new Refused('key', $table . ' ' . $e['cols']);
        }
        $insert_only = in_array($table, Tables::INSERT_ONLY, true);
        if ($e['op'] === 'I' && Ids::autoincrement_key($db->pdo(), trim(\Db::table($table), '`')) !== null && !Tables::in_block($device_id, $first)) {
            throw new Refused('id_block', $table . ' ' . json_encode($first));
        }
        // history keyed by another row (a sale's lines, a receiving's, a sale's coverage): a new row only of the device's own
        if ($e['op'] === 'I' && $insert_only && !Tables::in_block($device_id, $first)) {
            throw new Refused('insert_only', $table . ' ' . json_encode($first));
        }
        // a sale's own rows (its lines, payments, taxes, kits, coverage) change only while it is suspended, the device's
        // own sale too (Aikido: a completed sale's rows were changed through the sync); the sale row itself keeps its
        // own trigger (a completed sale is only ever voided)
        if ($e['op'] !== 'I' && $table !== 'sales' && in_array($table, Tables::SALES_FAMILY, true)) {
            $status = $db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $first]);
            if ($status !== null && (int) $status !== \Radiance\Pos\SaveRows::SUSPENDED) {
                throw new Refused('insert_only', $table . ' ' . json_encode($first));
            }
        }
        if ($e['op'] !== 'I' && in_array($table, Tables::INSERT_ONLY, true) && !Tables::in_block($device_id, $first)) {
            $suspended = in_array($table, Tables::SALES_FAMILY, true)
                && (int) ($db->value('SELECT sale_status FROM {sales} WHERE sale_id = :id', ['id' => $first]) ?? -1) === \Radiance\Pos\SaveRows::SUSPENDED;
            if (!$suspended) {
                throw new Refused('insert_only', $table . ' ' . json_encode($first));
            }
        }
    }

    /**
     * Who made the entry: a person who signed in on this device (the body's people: their token, good at the entry's own
     * time) and who holds a grant for that table (Tables::WRITE_MODULES); throws Refused 'person' or 'grant'
     * @param array<int, string> $people
     * @param array<string, bool> $grants what was found already, person:table => allowed
     */
    public static function made_by(object $db, int $device_id, array $e, array $people, array &$grants, ?int $now = null): void
    {
        $person = (int) ($e['person'] ?? 0);
        $token = $people[$person] ?? null;
        // good now, on the server's clock (the review of 2026-11-08), and when the entry was made
        if ($person <= 0 || !is_string($token) || !Devices::token_ok($db, $device_id, $person, $token, $now ?? time())
            || !Devices::token_ok($db, $device_id, $person, $token, intdiv((int) $e['hlc'], 1000000), Devices::TOKEN_SKEW)) {
            throw new Refused('person', 'person ' . $person);
        }
        $table = (string) $e['tbl'];
        $key = $person . ':' . $table;
        if (!array_key_exists($key, $grants)) {
            $grants[$key] = self::may_write($db, $person, $table);
        }
        if (!$grants[$key]) {
            throw new Refused('grant', $table . ' · person ' . $person);
        }
        self::beside($db, $device_id, $e, $person, $people, $now ?? time());
    }

    /** What a device's acknowledgement of a receiving notice changes (Notice_store::acknowledge) */
    public const ACKNOWLEDGE_COLUMNS = ['isAcknowledged', 'acknowledged_by', 'acknowledged_at', 'message', 'updated_at'];

    /**
     * The tables any grant writes (Tables::ANY_GRANT), only as a change writes them beside it (Aikido: a device wrote
     * the system's notices and put another employee's name on the activity log): a notice added is an Update notice
     * with no author or its own person as the author, its people added with it, never one deleted; a notice changed
     * only as its person's own acknowledgement (the notices grant); an activity row's person is nobody (0) or someone
     * who signed this push, their token good now
     * @param array<int, string> $people
     */
    private static function beside(object $db, int $device_id, array $e, int $person, array $people, int $now): void
    {
        $table = (string) $e['tbl'];
        if (!in_array($table, ['notices', 'notice_persons', 'rpos_activity', 'sales'], true)) {
            return;
        }
        $data = ($e['data'] ?? '') === '' ? [] : json_decode((string) $e['data'], true);
        $data = is_array($data) ? $data : [];
        $op = (string) ($e['op'] ?? '');
        if ($table === 'notice_persons' && $op !== 'I') {
            throw new Refused('system_only', $table . ' ' . $op);
        }
        if ($table === 'notices') {
            $author = $data['author_id'] ?? null;
            $added = $op === 'I' && ($data['category'] ?? null) === 'UPDATE' && ($author === null || (int) $author === 0 || (int) $author === $person);
            $columns = array_values(array_filter(explode(',', (string) ($e['cols'] ?? '')), static fn (string $c): bool => $c !== ''));
            $acknowledged = $op === 'U' && $columns !== [] && array_diff($columns, self::ACKNOWLEDGE_COLUMNS) === []
                && (int) ($data['acknowledged_by'] ?? 0) === $person && \Radiance\Grants::has_module($db, $person, 'notices');
            if (!$added && !$acknowledged) {
                throw new Refused('system_only', $table . ' ' . $op);
            }
        }
        // a sale's employee (who rang it, kept as a return's maker and left out of its alert) is the entry's person or
        // another who signed this push, as the activity log's (Aikido: Insufficient Verification of Data Authenticity)
        if ($table === 'sales' && array_key_exists('employee_id', $data)) {
            $employee = (int) $data['employee_id'];
            if ($employee !== $person && (!is_string($people[$employee] ?? null) || !Devices::token_ok($db, $device_id, $employee, $people[$employee], $now))) {
                throw new Refused('actor', 'sales employee ' . $employee);
            }
        }
        if ($table === 'rpos_activity') {
            $actor = (int) ($data['person_id'] ?? 0);
            if ($actor !== 0 && $actor !== $person
                && (!is_string($people[$actor] ?? null) || !Devices::token_ok($db, $device_id, $actor, $people[$actor], $now))) {
                throw new Refused('actor', 'person ' . $actor);
            }
        }
    }

    /** Whether a person's grants let them write a table from a device (Tables::WRITE_MODULES) */
    public static function may_write(object $db, int $person, string $table): bool
    {
        $modules = Tables::WRITE_MODULES[$table] ?? null;
        if ($modules === null) {
            return \Radiance\Grants::has_module($db, $person, 'employees');
        }
        foreach ($modules as $module) {
            if ($module === Tables::ANY_GRANT) {
                if ($db->value('SELECT 1 FROM {grants} WHERE person_id = :p LIMIT 1', ['p' => $person]) !== null) {
                    return true;
                }
            } elseif (\Radiance\Grants::has_module($db, $person, $module)) {
                return true;
            }
        }

        return false;
    }

    /** The first value of a key's JSON array */
    /**
     * The time an entry's change is kept and ordered by: the device's own, but never more than AHEAD past the server's
     * clock (Aikido: a device's far-future time would make every later change from the other devices lose to it). The
     * entry's hash still covers the time the device sent.
     */
    public static function stamp(int $hlc, int $now): int
    {
        return min($hlc, $now * 1000000 + self::AHEAD);
    }

    public static function first_key(string $pk): int|string
    {
        $key = json_decode($pk, true);

        return is_array($key) && isset($key[0]) && (is_int($key[0]) || is_string($key[0])) ? $key[0] : 0;
    }

    /** A refused write's reason, without the SQL state's prefix */
    private static function reason(\PDOException $x): string
    {
        return mb_substr((string) preg_replace('/^SQLSTATE\[[^\]]*\]:\s*/', '', $x->getMessage()), 0, 300);
    }
}

/** @internal the chain broke at this entry */
final class ChainBroken extends \RuntimeException
{
    public function __construct(public readonly int $seq)
    {
        parent::__construct('chain broken at ' . $seq);
    }
}

/** @internal an entry refused */
final class EntryRefused extends \RuntimeException
{
    public function __construct(public readonly int $seq, public readonly string $word, public readonly string $about)
    {
        parent::__construct('entry ' . $seq . ' refused: ' . $word);
    }
}
