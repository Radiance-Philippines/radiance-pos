<?php
namespace Radiance;

/**
 * Access keys (#213; owner, 2026-11-03/04, dialogs; the admin's side is radianceph#47): admin.radianceph.com > POS v3 >
 * a shop > Access keys makes a time-limited key; whoever types it on the shop's closed page or sign-in page ("Have an
 * access key?") is signed in by the key alone, named by the label typed when it was made (e.g. "Joenathan (JVM)"),
 * with the owner's rights, even while the shop is closed (ban) to everyone else. The owner's answers: not tied to a shop
 * user ("no just access key"), rights "just like owner", the expiry picked each time, revocable at any time.
 *
 * The key: "RAK-" and 6 groups of 5 of ALPHABET (no 0 O 1 I L U), e.g. RAK-7KQ2M-X9HCT-4WPZB-R3NVD-8FJ6S-TY2KE: 30
 * symbols of 30, about 147 random bits from the admin's CSPRNG. Typed in any case, with or without the dashes, spaces
 * or the RAK; canonical() writes it back in the form above.
 *
 * The admin's file, run/keys/<slug>.json in the radiance-pos home (as run/modes/<slug>.json is, core/ShopMode); the
 * admin writes it, the shop only reads it:
 *   {"v": 1, "shop": <slug>, "keys": [{"id": <16 lowercase hex>, "hash": "sha256:<64 hex>", "label": text,
 *    "expires_at": <ISO 8601, UTC>, "revoked": bool, "revoked_at": ?ISO, "revoked_by": ?email,
 *    "created_by": email, "created_at": ISO}], "by": email, "at": ISO}
 *   hash = sha256("rpos-access-key-v1:" . <slug> . ":" . <the key, canonical>), so only the hash is ever kept and an
 *   entry copied to another shop's file opens nothing. The key itself is shown once in the admin and kept nowhere.
 * The shop's file beside it, run/keys/<slug>.uses.json (the shop writes it, the admin only reads it, for its list):
 *   {"v": 1, "shop": <slug>, "keys": {<id>: {"uses": <sign-ins>, "first_used_at", "last_used_at", "last_seen_at"}}, "at"}
 *
 * Signing in (attempt(), modules/login key): a few tries per address per hour (TRIES in TRY_WINDOW, counted in the
 * shop's own folder, access-key-tries/), the typed key hashed and compared with EVERY key of the file in constant time
 * (hash_equals, no early end), then the key must be neither revoked nor past expires_at. Maintenance stays closed to
 * keys as to everyone ("We'll be right back"); ban, an overdue balance and normal let a good key in.
 *
 * Who the holder is in the shop's records: the shop needs an employee for a sale, a receiving, a cash count, an
 * expense. Radiance support's "super" carries the person of the shop's install (its name is Radiance's owner's) and
 * Radiance's own powers, so a key cannot be that person. Each key instead gets ONE employee row of its own the first
 * time it signs in (person()): first name = the label, username USERNAME . <key id> (no one can type it at the sign-in
 * page: core/Auth refuses it as an unknown name), password UNUSABLE_HASH (not a hash, so no password ever matches), and
 * every permission the shop has (the owner's job, "*", modules/employees Employee_rules::ROLES), given again at each
 * sign-in so a branch added since is in. It is left out of the shop's people as "super" is (Support::not_sql: the
 * Employees list, the pickers, the chat, notices, phones), its Employees form is refused, it cannot link a phone, and
 * its records (sales, receivings, the activity log) carry the label as the employee's name.
 *
 * The session: SESSION (the key's id) and its hash, label and end with the person; modules/guard checks it on every
 * request (check_session()): the key gone, revoked or past its end signs the holder out at once, with a plain message
 * (NOTICE) on the next page. Every row of the activity log written in it ends " · Access key: <label>" (core/Activity).
 * Never logged anywhere: the key itself.
 * Unit-tested: tests/AccessKeyTest.php; over HTTP: tests/AccessKeyHttpTest.php.
 */
final class AccessKey
{
    public const VERSION = 1;
    /** the key's symbols: no 0 O 1 I L U, the ones that are read for another */
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const PREFIX = 'RAK';
    public const GROUPS = 6;
    public const GROUP = 5;
    /** what is hashed with the shop's address and the key */
    public const CONTEXT = 'rpos-access-key-v1';
    /** a key's id, as the admin makes it */
    public const ID = '/^[0-9a-f]{16}$/D';
    /** a key's employee: its username's start (then the key's id), and its stored password (not a hash: nothing matches) */
    public const USERNAME = '~access-key:';
    public const UNUSABLE_HASH = '!access-key';
    /** at most this many refused tries from one address in TRY_WINDOW seconds */
    public const TRIES = 5;
    public const TRY_WINDOW = 3600;
    /** the longest label kept, and the longest text read as a key */
    public const LABEL_MAX = 60;
    public const INPUT_MAX = 100;
    /** the session's keys */
    public const SESSION = 'rpos_access_key';
    public const SESSION_HASH = 'rpos_access_key_hash';
    public const SESSION_LABEL = 'rpos_access_key_label';
    public const SESSION_UNTIL = 'rpos_access_key_until';
    public const SESSION_AT = 'rpos_access_key_at';
    public const SESSION_SEEN = 'rpos_access_key_seen';
    /** the message the next page shows once: ['type' => warning|danger, 'text' => ...] */
    public const NOTICE = 'rpos_access_key_notice';
    /** the holder's last request is written to the uses file at most this often */
    public const SEEN_EVERY = 60;

    /** @var \WeakMap<\PDO, array<int, string>>|null per connection: the keys' employees, person id => key id */
    private static ?\WeakMap $people = null;

    // ------------------------------------------------------------------ the key's text

    /** The key as typed, in its one written form (RAK-XXXXX-...), or null when it is not one */
    public static function canonical(mixed $typed): ?string
    {
        if (!is_string($typed) || $typed === '' || strlen($typed) > self::INPUT_MAX) {
            return null;
        }
        $text = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($typed));
        $length = self::GROUPS * self::GROUP;
        if (strlen($text) === $length + strlen(self::PREFIX) && str_starts_with($text, self::PREFIX)) {
            $text = substr($text, strlen(self::PREFIX));
        }
        if (strlen($text) !== $length || strspn($text, self::ALPHABET) !== $length) {
            return null;
        }

        return self::PREFIX . '-' . implode('-', str_split($text, self::GROUP));
    }

    /** What the admin's file keeps of a key: "sha256:" and the hex of sha256(CONTEXT:<slug>:<canonical key>) */
    public static function hash(string $slug, string $canonical): string
    {
        return 'sha256:' . hash('sha256', self::CONTEXT . ':' . $slug . ':' . $canonical);
    }

    // ------------------------------------------------------------------ the admin's file

    /** The radiance-pos home's run/keys folder */
    public static function dir(string $home): string
    {
        return rtrim($home, '/') . '/run/keys';
    }

    /**
     * The shop's keys from the admin's file, each checked; a missing or broken file, or one for another shop, is none
     * @return list<array{id: string, hash: string, label: string, expires_at: int, revoked: bool, created_by: string, created_at: ?int}>
     */
    public static function keys(string $home, string $slug): array
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            return [];
        }
        $data = json_decode((string) @file_get_contents(self::dir($home) . '/' . $slug . '.json'), true);
        if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION || ($data['shop'] ?? null) !== $slug || !is_array($data['keys'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($data['keys'] as $key) {
            $id = is_array($key) ? ($key['id'] ?? null) : null;
            $hash = is_array($key) ? ($key['hash'] ?? null) : null;
            $until = is_array($key) && is_string($key['expires_at'] ?? null) ? strtotime($key['expires_at']) : false;
            if (!is_string($id) || preg_match(self::ID, $id) !== 1 || !is_string($hash) || preg_match('/^sha256:[0-9a-f]{64}$/D', $hash) !== 1 || $until === false) {
                continue;
            }
            $at = is_string($key['created_at'] ?? null) ? strtotime($key['created_at']) : false;
            $out[] = [
                'id' => $id,
                'hash' => $hash,
                'label' => self::label_of($key['label'] ?? null),
                'expires_at' => (int) $until,
                // anything but a plain false is revoked: a hand-edited file errs on the closed side
                'revoked' => ($key['revoked'] ?? false) !== false,
                'created_by' => is_string($key['created_by'] ?? null) ? mb_substr($key['created_by'], 0, 254) : '',
                'created_at' => $at === false ? null : (int) $at,
            ];
        }

        return $out;
    }

    /** A label as kept and shown: one line, at most LABEL_MAX characters; "Access key" when there is none */
    public static function label_of(mixed $label): string
    {
        $text = is_string($label) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label)) : '';

        return $text === '' ? 'Access key' : mb_substr($text, 0, self::LABEL_MAX);
    }

    /**
     * The key whose hash is $hash, or null: every key is compared, in constant time, whatever matched before, so how
     * long it takes says nothing of which key (or whether one) matched
     * @param list<array{id: string, hash: string}> $keys
     */
    public static function find(array $keys, string $hash): ?array
    {
        $found = null;
        foreach ($keys as $key) {
            if (hash_equals($key['hash'], $hash) && $found === null) {
                $found = $key;
            }
        }

        return $found;
    }

    /** One key by its id, or null */
    public static function by_id(array $keys, string $id): ?array
    {
        foreach ($keys as $key) {
            if ($key['id'] === $id) {
                return $key;
            }
        }

        return null;
    }

    /** 'active', 'expired' or 'revoked' at $now */
    public static function state(array $key, int $now): string
    {
        return $key['revoked'] ? 'revoked' : ($now >= $key['expires_at'] ? 'expired' : 'active');
    }

    // ------------------------------------------------------------------ tries per address

    /** The shop's own folder of refused tries: <tenant dir>/access-key-tries */
    public static function tries_dir(string $tenant_dir): string
    {
        return rtrim($tenant_dir, '/') . '/access-key-tries';
    }

    /**
     * Whether $ip has used its tries ([limited, first time this window]); a refused try is counted with refused(). The
     * address is kept only as a hash. A folder that cannot be made or read refuses (closed rather than open).
     * @return array{0: bool, 1: bool, 2: int} [limited, said for the first time this window, seconds until a try is back]
     */
    public static function limited(string $dir, string $ip, int $now): array
    {
        return self::tries($dir, $ip, $now, static function (array &$t) use ($now): array {
            if (count($t['fails']) < self::TRIES) {
                return [false, false, 0];
            }
            $first = $t['said'] === null || $t['said'] < $now - self::TRY_WINDOW;
            if ($first) {
                $t['said'] = $now;
            }

            return [true, $first, max(60, min($t['fails']) + self::TRY_WINDOW - $now)];
        });
    }

    /**
     * limited(), and when not, the try counted at once under the same lock (Aikido: Missing Rate Limiting: tries sent
     * together can't all pass the check before any is counted); a try that signs in gives it back with released()
     * @return array{0: bool, 1: bool, 2: int}
     */
    public static function claimed(string $dir, string $ip, int $now): array
    {
        return self::tries($dir, $ip, $now, static function (array &$t) use ($now): array {
            if (count($t['fails']) < self::TRIES) {
                $t['fails'][] = $now;

                return [false, false, 0];
            }
            $first = $t['said'] === null || $t['said'] < $now - self::TRY_WINDOW;
            if ($first) {
                $t['said'] = $now;
            }

            return [true, $first, max(60, min($t['fails']) + self::TRY_WINDOW - $now)];
        });
    }

    /** A claimed try that signed in is not a refused one: it comes off $ip's count */
    public static function released(string $dir, string $ip, int $now): void
    {
        self::tries($dir, $ip, $now, static function (array &$t) use ($now): array {
            $at = array_search($now, $t['fails'], true);
            if ($at !== false) {
                array_splice($t['fails'], (int) $at, 1);
            }

            return [];
        });
    }

    /** Count one refused try from $ip */
    public static function refused(string $dir, string $ip, int $now): void
    {
        self::tries($dir, $ip, $now, static function (array &$t) use ($now): array {
            $t['fails'][] = $now;

            return [];
        });
    }

    /**
     * @param callable(array{fails: list<int>, said: ?int}): array $work
     */
    private static function tries(string $dir, string $ip, int $now, callable $work): array
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return [true, false, self::TRY_WINDOW];
        }
        // the files of addresses not seen for a day go now and then (by the files' own clock)
        if (random_int(1, 20) === 1) {
            foreach (glob($dir . '/*.json') ?: [] as $old) {
                $at = @filemtime($old);
                if ($at !== false && $at < time() - 86400) {
                    @unlink($old);
                }
            }
        }
        $handle = @fopen($dir . '/' . hash('sha256', $ip) . '.json', 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return [true, false, self::TRY_WINDOW];
        }
        try {
            $data = json_decode((string) stream_get_contents($handle), true);
            $t = [
                'fails' => array_values(array_filter(is_array($data['fails'] ?? null) ? $data['fails'] : [], static fn ($at): bool => is_int($at) && $at > $now - self::TRY_WINDOW)),
                'said' => is_int($data['said'] ?? null) ? $data['said'] : null,
            ];
            $result = $work($t);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($t));
            fflush($handle);

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    // ------------------------------------------------------------------ signing in

    /**
     * Check a typed key for this shop: ['ok' => true, 'key' => ...] or ['ok' => false, 'reason' => limited | maintenance |
     * malformed | unknown | expired | revoked | no_shop, 'key' => the key when it was one (expired, revoked), 'wait' =>
     * seconds (limited), 'first' => the first refusal of a limited window]. Every refusal but "limited" counts as a try.
     * The key is never kept, written or logged here.
     * @param array{mode: string} $mode the shop's mode (core/ShopMode)
     */
    public static function attempt(string $home, string $tenant_dir, string $slug, mixed $typed, string $ip, array $mode, int $now): array
    {
        $dir = self::tries_dir($tenant_dir);
        // the try is counted before the key is looked at (claimed); only one that signs in gives it back
        [$limited, $first, $wait] = self::claimed($dir, $ip, $now);
        if ($limited) {
            return ['ok' => false, 'reason' => 'limited', 'first' => $first, 'wait' => $wait, 'key' => null];
        }
        $no = static fn (string $reason, ?array $key = null): array => ['ok' => false, 'reason' => $reason, 'key' => $key];
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            return $no('no_shop');
        }
        if ($mode['mode'] === 'maintenance') {
            return $no('maintenance');
        }
        $canonical = self::canonical($typed);
        // the file is read and every key compared even for a text that is not a key, so both take about as long
        $keys = self::keys($home, $slug);
        $key = self::find($keys, self::hash($slug, $canonical ?? str_repeat('-', 39)));
        if ($canonical === null) {
            return $no('malformed');
        }
        if ($key === null) {
            return $no('unknown');
        }
        $state = self::state($key, $now);
        if ($state !== 'active') {
            return $no($state, $key);
        }
        self::released($dir, $ip, $now);

        return ['ok' => true, 'key' => $key];
    }

    // ------------------------------------------------------------------ the key's employee

    /** A key's employee's username */
    public static function username(string $id): string
    {
        return self::USERNAME . $id;
    }

    /** Whether a username is a key's (any case: the column is NOCASE), so no one else may take it or sign in with it */
    public static function is_name(string $username): bool
    {
        return str_starts_with(strtolower(trim($username)), self::USERNAME);
    }

    /**
     * The keys' employees in this shop file: person id => key id
     * @return array<int, string>
     */
    public static function people(object $db): array
    {
        self::$people ??= new \WeakMap();
        $pdo = $db->pdo();
        if (!isset(self::$people[$pdo])) {
            $out = [];
            foreach ($db->select('SELECT person_id, username FROM {employees} WHERE substr(username, 1, :n) = :p', ['n' => strlen(self::USERNAME), 'p' => self::USERNAME]) as $row) {
                $id = substr((string) $row['username'], strlen(self::USERNAME));
                if (preg_match(self::ID, $id) === 1) {
                    $out[(int) $row['person_id']] = $id;
                }
            }
            self::$people[$pdo] = $out;
        }

        return self::$people[$pdo];
    }

    /** Whether $person_id is a key's employee */
    public static function is(object $db, int $person_id): bool
    {
        return $person_id > 0 && isset(self::people($db)[$person_id]);
    }

    /** Forget what was read (a test, or a key's employee just made) */
    public static function forget(): void
    {
        self::$people = null;
    }

    /**
     * The key's employee, made the first time the key signs in, its name the label and its permissions the owner's:
     * every permission the shop has (given again each time, so a branch added since is in). Returns its person id.
     * @param array{id: string, label: string, created_by: string} $key
     */
    public static function person(object $db, array $key, int $now): int
    {
        $username = self::username($key['id']);
        $id = (int) $db->transaction(static function (object $db) use ($key, $username, $now): int {
            $id = (int) ($db->value('SELECT person_id FROM {employees} WHERE username = :u', ['u' => $username]) ?? 0);
            if ($id === 0) {
                $id = $db->insert('people', ['first_name' => $key['label'], 'last_name' => '', 'gender' => null, 'phone_number' => '', 'email' => '',
                    'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '',
                    'comments' => 'Access key from Radiance (admin.radianceph.com)' . ($key['created_by'] !== '' ? ', made by ' . $key['created_by'] : '') . ', first used ' . date('Y-m-d H:i', $now)]);
                $db->insert('employees', ['username' => $username, 'password' => self::UNUSABLE_HASH, 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
            } else {
                $db->update('people', ['first_name' => $key['label'], 'last_name' => ''], 'person_id = :id', ['id' => $id]);
                $db->update('employees', ['password' => self::UNUSABLE_HASH, 'hash_version' => 2, 'deleted' => 0], 'person_id = :id', ['id' => $id]);
            }
            // the owner's job: every switch and report, every branch (Employee_rules::ROLES 'owner' => ['*']); where each
            // module shows as the Employees form writes it (MENU_MAP), its sub-permissions '--'
            require_once dirname(__DIR__) . '/modules/employees/lib/Employee_rules.php';
            $insert = $db->driver() === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            foreach ($db->select('SELECT permission_id, module_id FROM {permissions} ORDER BY permission_id') as $p) {
                $permission = (string) $p['permission_id'];
                $group = strcasecmp($permission, (string) $p['module_id']) === 0 ? (\Employee_rules::MENU_MAP[strtolower($permission)] ?? 'home') : '--';
                $db->exec($insert . ' INTO {grants} (permission_id, person_id, menu_group) VALUES (:p, :id, :g)', ['p' => $permission, 'id' => $id, 'g' => $group]);
            }

            return $id;
        });
        self::forget();

        return $id;
    }

    // ------------------------------------------------------------------ the session

    /** The new session of a key that was accepted: a fresh id, its employee as the person, the key's id, hash, label, end */
    public static function start(int $person_id, array $key, int $now): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION = [
            'rpos_csrf' => bin2hex(random_bytes(32)),
            'rpos_person_id' => $person_id,
            'rpos_menu_group' => 'home',
            self::SESSION => $key['id'],
            self::SESSION_HASH => $key['hash'],
            self::SESSION_LABEL => $key['label'],
            self::SESSION_UNTIL => $key['expires_at'],
            self::SESSION_AT => $now,
            self::SESSION_SEEN => $now,
        ];
    }

    /** The session's key label, when this is a key's session (its flag and a person), else null */
    public static function label(?array $session = null): ?string
    {
        $session ??= $_SESSION ?? [];
        $id = $session[self::SESSION] ?? null;

        return is_string($id) && $id !== '' && (int) ($session['rpos_person_id'] ?? 0) > 0 ? (string) ($session[self::SESSION_LABEL] ?? '') : null;
    }

    /** Whether this request is a key's session: the flag, and its person is that key's employee */
    public static function signed_in(object $db, ?array $session = null): bool
    {
        $session ??= $_SESSION ?? [];
        $person = (int) ($session['rpos_person_id'] ?? 0);

        return self::label($session) !== null && (self::people($db)[$person] ?? null) === $session[self::SESSION];
    }

    /** How an activity row made in a key's session names who did it: "Access key: <label>" */
    public static function tag(string $label): string
    {
        return 'Access key: ' . $label;
    }

    /**
     * modules/guard, every request: 'none' (no key, not a key's employee), 'ok', or the reason the session ends at
     * once: 'expired', 'revoked', 'gone' (no such key in the admin's file any more, or another key under its id),
     * 'not_key' (the flag, but the person is not that key's employee), 'no_flag' (a key's employee without the flag)
     * @param array<string, mixed> $session
     */
    public static function check_session(object $db, array &$session, string $home, string $slug, int $now): string
    {
        $person = (int) ($session['rpos_person_id'] ?? 0);
        if ($person <= 0) {
            return 'none';
        }
        $flag = isset($session[self::SESSION]);
        $own = self::people($db)[$person] ?? null;
        if (!$flag) {
            return $own === null ? 'none' : 'no_flag';
        }
        if ($own === null || !is_string($session[self::SESSION]) || $own !== $session[self::SESSION]) {
            return 'not_key';
        }
        $key = self::by_id(self::keys($home, $slug), $own);
        if ($key === null || !hash_equals($key['hash'], (string) ($session[self::SESSION_HASH] ?? ''))) {
            return 'gone';
        }
        $state = self::state($key, $now);
        if ($state !== 'active') {
            return $state;
        }
        $session[self::SESSION_LABEL] = $key['label'];
        $session[self::SESSION_UNTIL] = $key['expires_at'];
        if ($now - (int) ($session[self::SESSION_SEEN] ?? 0) >= self::SEEN_EVERY) {
            $session[self::SESSION_SEEN] = $now;
            self::used($home, $slug, $key['id'], $now, false);
        }

        return 'ok';
    }

    // ------------------------------------------------------------------ the uses file (the admin's list reads it)

    /**
     * A sign-in with the key ($sign_in) or a request in its session: run/keys/<slug>.uses.json, written whole and put in
     * place, one writer at a time. Never fails a page.
     */
    public static function used(string $home, string $slug, string $id, int $now, bool $sign_in): void
    {
        $dir = self::dir($home);
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1 || preg_match(self::ID, $id) !== 1 || !is_dir($dir)) {
            return;
        }
        $lock = @fopen($dir . '/.' . $slug . '.uses.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return;
        }
        try {
            $file = $dir . '/' . $slug . '.uses.json';
            $data = json_decode((string) @file_get_contents($file), true);
            $keys = is_array($data['keys'] ?? null) ? $data['keys'] : [];
            $one = is_array($keys[$id] ?? null) ? $keys[$id] : [];
            $at = gmdate('Y-m-d\TH:i:s\Z', $now);
            $one = [
                'uses' => (int) ($one['uses'] ?? 0) + ($sign_in ? 1 : 0),
                'first_used_at' => is_string($one['first_used_at'] ?? null) ? $one['first_used_at'] : $at,
                'last_used_at' => $sign_in || !is_string($one['last_used_at'] ?? null) ? $at : $one['last_used_at'],
                'last_seen_at' => $at,
            ];
            $keys[$id] = $one;
            $tmp = $dir . '/.' . $slug . '.uses.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, (string) json_encode(['v' => self::VERSION, 'shop' => $slug, 'keys' => $keys, 'at' => $at], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false
                || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
                @unlink($tmp);
                error_log('radiance-pos: run/keys/' . $slug . '.uses.json could not be written');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ------------------------------------------------------------------ words

    /** "3 days 4 h", "5 h 12 min", "12 min", "less than a minute" left until $until, in the page's language */
    public static function left(int $until, int $now): string
    {
        $s = max(0, $until - $now);
        if ($s >= 86400) {
            return Lang::line('rpos_access_key_left_days', (string) intdiv($s, 86400), (string) intdiv($s % 86400, 3600));
        }
        if ($s >= 3600) {
            return Lang::line('rpos_access_key_left_hours', (string) intdiv($s, 3600), (string) intdiv($s % 3600, 60));
        }

        return $s >= 60 ? Lang::line('rpos_access_key_left_minutes', (string) intdiv($s, 60)) : Lang::line('rpos_access_key_left_soon');
    }

    /** The message that says why a session ended ('expired', 'revoked', other), in the page's language */
    public static function ended_line(string $reason): string
    {
        return Lang::line(match ($reason) {
            'expired' => 'rpos_access_key_ended_expired',
            'revoked' => 'rpos_access_key_ended_revoked',
            default => 'rpos_access_key_ended_gone',
        });
    }

    /** The message of a refused try, in the page's language */
    public static function refused_line(array $result): string
    {
        return match ($result['reason']) {
            'limited' => Lang::line('rpos_access_key_limited', (string) max(1, (int) ceil(((int) ($result['wait'] ?? 3600)) / 60))),
            'maintenance' => Lang::line('rpos_access_key_maintenance'),
            'expired' => Lang::line('rpos_access_key_expired'),
            'revoked' => Lang::line('rpos_access_key_revoked'),
            default => Lang::line('rpos_access_key_wrong'),
        };
    }
}
