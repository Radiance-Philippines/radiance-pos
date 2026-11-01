<?php
namespace Radiance;

/**
 * The phone alerts (#175; owner's dialogs 2026-10-31; docs/android/DESIGN.md section 5; migration 0029): what happened,
 * for the people it is for, on their linked phone (core/Phones) even with the app closed. POS v3 never holds the
 * Firebase key: it writes what to send to run/push/out/<slug>/, and admin.radianceph.com sends it (radianceph#34).
 *
 *   token()      the app's Firebase token for its phone (api/v1/push), "" clears it
 *   add()        an alert for people, in the change's own transaction: one row of rpos_push_queue per person whose
 *                phone has a token, its title and body in that person's language; never throws (an alert must never
 *                stop a sale, a count or a message)
 *   with_grant() the people of a module grant with a phone for alerts (Reports: the money ones; Employees: the
 *                timesheet's), not Radiance support, not the ones named
 *   soon()       flush() when this request ends (add() and token() ask for it; Phones' unlink too)
 *   flush()      after the request: the queue written out as one file and emptied; the tokens the admin found gone
 *                (run/push/dead/<slug>.json) cleared first; this shop's phones listed again (run/push/tokens/<slug>.json,
 *                for Radiance's own notices)
 * Unit-tested: tests/PushTest.php.
 */
final class Push
{
    public const KINDS = ['sale_voided', 'cash_short', 'cash_over', 'day_closed', 'chat', 'notice', 'clock_cheat', 'phone_waiting', 'test'];
    public const TITLE_MAX = 100;
    public const BODY_MAX = 240;
    public const TAG_MAX = 64;
    /** an FCM registration token (they are about 160 characters; the room is Firebase's to use) */
    public const TOKEN = '/^[A-Za-z0-9_:-]{20,4096}$/D';
    /** a queued alert older than this is dropped, not sent late */
    public const KEEP_SECONDS = 3600;
    public const SLUG = '/^[a-z0-9][a-z0-9-]{0,62}$/D';

    /** @var array<int, object> the connections with alerts queued in this request (flushed at its end) */
    private static array $queued = [];
    private static bool $at_end = false;

    /** Set (or with "" clear) the Firebase token of a phone; false for a token that isn't one */
    public static function token(object $db, int $phone_id, string $token): bool
    {
        $token = trim($token);
        if ($token !== '' && preg_match(self::TOKEN, $token) !== 1) {
            return false;
        }
        // a token is one phone's: one that moved (a reinstall, a second link) leaves the phone it was on
        if ($token !== '') {
            $db->exec("UPDATE {rpos_phones} SET push_token = '' WHERE push_token = :t AND phone_id <> :id", ['t' => $token, 'id' => $phone_id]);
        }
        $db->exec('UPDATE {rpos_phones} SET push_token = :t WHERE phone_id = :id', ['t' => $token, 'id' => $phone_id]);
        self::soon($db);

        return true;
    }

    /**
     * Queue an alert for each of $person_ids whose phone takes alerts
     * @param iterable<int|string> $person_ids
     * @param \Closure(string $language): array{0: string, 1: string} $text the title and body in a language code
     * @param string $path on the shop's address ("sales/receipt/12"; "" = Home), opened when the alert is tapped
     * @return int the alerts queued
     */
    public static function add(object $db, iterable $person_ids, string $kind, \Closure $text, string $path, string $tag, string $now): int
    {
        if ($db instanceof Pos\Store) {
            if (!$db instanceof Pos\SqliteStore) {
                return 0;
            }
            $db = $db->db();
        }
        if (!in_array($kind, self::KINDS, true)) {
            return 0;
        }
        $ids = [];
        foreach ($person_ids as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        if ($ids === []) {
            return 0;
        }
        try {
            $n = 0;
            foreach (self::phones($db, array_keys($ids)) as $phone) {
                [$title, $body] = $text($phone['language']);
                $db->exec('INSERT INTO {rpos_push_queue} (phone_id, person_id, kind, title, body, path, tag, created_at) VALUES (:phone, :person, :kind, :title, :body, :path, :tag, :at)', [
                    'phone' => $phone['phone_id'], 'person' => $phone['person_id'], 'kind' => $kind,
                    'title' => self::cut($title, self::TITLE_MAX), 'body' => self::cut($body, self::BODY_MAX),
                    'path' => ltrim($path, '/'), 'tag' => self::cut((string) preg_replace('/[^A-Za-z0-9_.:-]/', '', $tag), self::TAG_MAX), 'at' => $now,
                ]);
                $n++;
            }
        } catch (\Throwable $e) {
            error_log('radiance-pos push: ' . $kind . ' not queued: ' . $e->getMessage());

            return 0;
        }
        if ($n > 0) {
            self::soon($db);
        }

        return $n;
    }

    /**
     * The people with a module's grant whose phone takes alerts, not Radiance support, not $not (the one who did it)
     * @param list<int> $not
     * @return list<int>
     */
    public static function with_grant(object $db, string $module, array $not = []): array
    {
        if ($db instanceof Pos\Store) {
            if (!$db instanceof Pos\SqliteStore) {
                return [];
            }
            $db = $db->db();
        }
        try {
            $rows = $db->select("SELECT DISTINCT p.person_id FROM {rpos_phones} p JOIN {employees} e ON e.person_id = p.person_id WHERE p.revoked_at IS NULL AND p.waiting = 0 AND p.push_token <> '' AND e.deleted = 0");
        } catch (\Throwable $e) {
            return []; // a shop file without migration 0027 yet
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['person_id'];
            if (!in_array($id, $not, true) && !Support::is($db, $id) && Grants::has_module($db, $id, $module)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * Write the queue out: one file run/push/out/<slug>/<stamp>-<8 hex>.json with every alert still worth sending,
     * then the rows go (both in one transaction, so an alert is written once). The dead tokens are cleared first, and
     * run/push/tokens/<slug>.json is written again.
     * @return int the alerts written out
     */
    public static function flush(object $db, string $home, string $slug, string $base_url, string $now): int
    {
        if (preg_match(self::SLUG, $slug) !== 1 || !is_dir(rtrim($home, '/') . '/run')) {
            return 0;
        }
        $dir = rtrim($home, '/') . '/run/push';
        self::clear_dead($db, $dir . '/dead/' . $slug . '.json');
        $base = rtrim($base_url, '/') . '/';
        $old = date('Y-m-d H:i:s', strtotime($now) - self::KEEP_SECONDS);
        $sent = $db->transaction(static function (object $db) use ($dir, $slug, $base, $old, $now): int {
            $rows = $db->select("SELECT q.*, p.push_token FROM {rpos_push_queue} q JOIN {rpos_phones} p ON p.phone_id = q.phone_id
                WHERE q.created_at >= :old AND p.revoked_at IS NULL AND p.waiting = 0 AND p.push_token <> '' ORDER BY q.push_id LIMIT 200", ['old' => $old]);
            $last = $rows === [] ? 0 : (int) end($rows)['push_id'];
            // what is written out goes, and with it what can't be sent any more (too old, its phone unlinked)
            $db->exec("DELETE FROM {rpos_push_queue} WHERE push_id <= :last OR created_at < :old
                OR phone_id NOT IN (SELECT phone_id FROM {rpos_phones} WHERE revoked_at IS NULL AND waiting = 0 AND push_token <> '')", ['last' => $last, 'old' => $old]);
            if ($rows === []) {
                return 0;
            }
            $messages = array_map(static fn (array $r): array => [
                'id' => (int) $r['push_id'], 'token' => (string) $r['push_token'], 'kind' => (string) $r['kind'],
                'title' => (string) $r['title'], 'body' => (string) $r['body'], 'url' => $base . (string) $r['path'], 'tag' => (string) $r['tag'],
            ], $rows);
            $name = date('Ymd\THis', strtotime($now)) . '-' . bin2hex(random_bytes(4)) . '.json';
            self::put($dir . '/out/' . $slug, $name, ['v' => 1, 'shop' => $slug, 'made' => date('c', strtotime($now)), 'messages' => $messages]);

            return count($messages);
        });
        self::write_tokens($db, $dir . '/tokens', $slug, $now);

        return $sent;
    }

    /** This shop's phones with a token, for Radiance's own notices (run/push/tokens/<slug>.json) */
    public static function write_tokens(object $db, string $dir, string $slug, string $now): void
    {
        try {
            $phones = array_map(static fn (array $p): array => ['token' => $p['token'], 'lang' => $p['language']], self::phones($db, null));
        } catch (\Throwable $e) {
            return;
        }
        $path = $dir . '/' . $slug . '.json';
        $was = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (is_array($was) && ($was['phones'] ?? null) === $phones) {
            return;
        }
        self::put($dir, $slug . '.json', ['v' => 1, 'shop' => $slug, 'at' => date('c', strtotime($now)), 'phones' => $phones]);
    }

    /**
     * The current phones with a token (of $person_ids, or every one), each with its person's language; never Radiance
     * support's
     * @param list<int>|null $person_ids
     * @return list<array{phone_id: int, person_id: int, token: string, language: string}>
     */
    private static function phones(object $db, ?array $person_ids): array
    {
        $in = '';
        $args = [];
        if ($person_ids !== null) {
            foreach (array_values($person_ids) as $i => $id) {
                $args['p' . $i] = $id;
            }
            $in = ' AND p.person_id IN (:' . implode(', :', array_keys($args)) . ')';
        }
        $rows = $db->select("SELECT p.phone_id, p.person_id, p.push_token, e.language_code FROM {rpos_phones} p JOIN {employees} e ON e.person_id = p.person_id
            WHERE p.revoked_at IS NULL AND p.waiting = 0 AND p.push_token <> '' AND e.deleted = 0" . $in . Support::not_sql($db, 'p.person_id') . ' ORDER BY p.phone_id', $args);
        $shop = AppConfig::get('language_code', 'en-US') ?: 'en-US';

        return array_map(static fn (array $r): array => [
            'phone_id' => (int) $r['phone_id'], 'person_id' => (int) $r['person_id'], 'token' => (string) $r['push_token'],
            'language' => trim((string) $r['language_code']) !== '' ? trim((string) $r['language_code']) : $shop,
        ], $rows);
    }

    /** The tokens Firebase said are gone (the admin's file): off their phones */
    private static function clear_dead(object $db, string $path): void
    {
        if (!is_file($path) || filesize($path) > 1048576) {
            return;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        $tokens = array_values(array_filter((array) ($data['tokens'] ?? []), static fn ($t): bool => is_string($t) && preg_match(self::TOKEN, $t) === 1));
        foreach (array_chunk($tokens, 100) as $chunk) {
            $args = [];
            foreach ($chunk as $i => $t) {
                $args['t' . $i] = $t;
            }
            $db->exec("UPDATE {rpos_phones} SET push_token = '' WHERE push_token IN (:" . implode(', :', array_keys($args)) . ')', $args);
        }
    }

    /**
     * Flush this connection's queue when the request ends (its transaction is over by then: committed, or gone); also
     * after a phone was unlinked, so its token leaves run/push/tokens at once
     */
    public static function soon(object $db): void
    {
        self::$queued[spl_object_id($db)] = $db;
        if (self::$at_end || !defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR') || !defined('BASE_URL')) {
            return;
        }
        self::$at_end = true;
        register_shutdown_function(static function (): void {
            foreach (self::$queued as $db) {
                try {
                    self::flush($db, ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT, BASE_URL, date('Y-m-d H:i:s'));
                } catch (\Throwable $e) {
                    error_log('radiance-pos push: not written out: ' . $e->getMessage());
                }
            }
            self::$queued = [];
        });
    }

    private static function cut(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    /** Write a file whole, then put it in place (0600): the admin never reads half of one */
    private static function put(string $dir, string $name, array $data): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('run/push: ' . $dir . ' could not be made');
        }
        $tmp = $dir . '/.' . $name . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) === false) {
            throw new \RuntimeException('run/push: ' . $name . ' could not be written');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $dir . '/' . $name)) {
            @unlink($tmp);
            throw new \RuntimeException('run/push: ' . $name . ' could not be put in place');
        }
    }
}
