<?php
namespace Radiance;

/**
 * The encrypted, read-only cache of a retired shop's accounts, IAM P3a (radiance-pos #366; migrations/0070; radianceph
 * docs/IAM.md §4.15 and §API (P3) 2, 3, 4, 12; radianceph PR #138; owner, 2026-11-16: "Radiance ID is the master; each
 * retired shop keeps an encrypted, read-only cache of its own accounts, used only when Radiance ID can't be reached").
 *
 * - One row a person (rpos_iam_cache). The secrets (the hash and the authenticator secret) are only in `box`:
 *   XChaCha20-Poly1305 (IETF) under the shop's cache key, a random 24-byte nonce, and the row's plain columns as the
 *   associated data (the contract's lines joined by "\n"), stored as `c1.<key id>.<base64 of nonce || ciphertext>`. A copied
 *   file shows no hash; a box moved to another row, or a row whose plain columns were edited (a pause taken off), no longer
 *   opens: such a row is DAMAGED, never used, and re-sent by the nightly check.
 * - The cache key (32 random bytes, base64) is a file of the POS host, run/keys/iam-cache/<slug>.key (0600 in a 0700 folder),
 *   never in the shop folder, the shop file, a backup or a release. Its id (the first 16 hex of HMAC-SHA256(key,
 *   "rpos-iam-cache-key-id-v1")) is kept in rpos_iam_cache_state.key_id. A lost key loses nothing: a new key and a pull from 0.
 * - The POS host's seal key (X25519, run/keys/iam-seal, tools/iam-keys.php --seal): Radiance ID seals every entry's secrets to
 *   it; a page is opened here and put in its row's box at once, the plain hash only held in memory.
 * - A page is applied whole or not at all (apply_page): an entry replaces its row when its seq is higher, when the row is
 *   missing or damaged, or when `full`; then the shop follows Radiance ID for what both keep (the username, a deletion, the
 *   new-password state, a newer password_at that ends the person's device tokens).
 * Never a hash, a password, a sealed value or a key in a log, a file, an exception's message or an answer. Tests:
 * tests/RadianceIdCacheTest.php (the contract's fixed box), tests/RadianceIdRetiredTest.php.
 */
final class RadianceIdCache
{
    public const TABLE = 'rpos_iam_cache';
    public const STATE = 'rpos_iam_cache_state';
    /** What employees.password holds once a person's password lives only in Radiance ID */
    public const MARKER = '!radiance-id';
    public const KEY_DIR = 'iam-cache';
    public const SEAL_FILE = 'iam-seal';
    /** The box's first associated-data line: version 1 (a `c1.` box, no ban) and, from migration 0071 (IAM Ban), version 2 (`c2.`, `banned` bound) */
    public const BOX_V1 = 'rpos-iam-cache-v1';
    public const BOX = 'rpos-iam-cache-v2';
    public const KEY_ID_LABEL = 'rpos-iam-cache-key-id-v1';
    public const KINDS = ['bcrypt', 'md5_wrapped', 'argon2id'];
    public const NEW_PASSWORD = ['due', 'declined', 'none'];
    /** The last passed check older than this (7 days): the cache still answers, counted as stale */
    public const STALE = 604800;
    /** The nightly check is due when the last one went more than this long ago (24 hours) */
    public const CHECK_EVERY = 86400;
    /** The counts not yet reported (the pull's `fallbacks`) */
    public const KINDS_COUNTED = ['cache', 'cache_stale', 'cache_missing', 'change_wait'];

    /** @var \WeakMap<object, bool>|null per connection: the shop file has migration 0070's tables */
    private static ?\WeakMap $has = null;

    // ---- the shop file's state ------------------------------------------------------------------------------------

    /** Whether the shop file has migration 0070's tables (read once per connection) */
    public static function table(object $db): bool
    {
        if (!method_exists($db, 'pdo')) {
            return false; // a test's small stand-in for the shop's Db: no shop file to look in
        }
        self::$has ??= new \WeakMap();
        $pdo = $db->pdo();
        if (!isset(self::$has[$pdo])) {
            $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN (?, ?)");
            $stmt->execute([$prefix . self::TABLE, $prefix . self::STATE]);
            self::$has[$pdo] = (int) $stmt->fetchColumn() === 2;
        }

        return self::$has[$pdo];
    }

    /** @var \WeakMap<object, array<string, bool>>|null per connection: the tables of migration 0070 that were looked for */
    private static ?\WeakMap $extra = null;

    /**
     * Whether the shop file has one more table of migration 0070 (the limiter's tries, the undo queue), read once per connection: a file
     * without it never throws from the methods that use it (they do nothing), so no caller's catch can be left half done
     */
    public static function has(object $db, string $name): bool
    {
        if (!method_exists($db, 'pdo')) {
            return false;
        }
        self::$extra ??= new \WeakMap();
        $pdo = $db->pdo();
        $known = self::$extra[$pdo] ?? [];
        if (!isset($known[$name])) {
            $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$prefix . $name]);
            $known[$name] = (int) $stmt->fetchColumn() === 1;
            self::$extra[$pdo] = $known;
        }

        return $known[$name];
    }

    /**
     * The one state row, made when it is not there yet; null when the shop file has no table (or is not SQLite)
     * @return array<string, mixed>|null
     */
    public static function state(object $db): ?array
    {
        if (!method_exists($db, 'driver') || $db->driver() !== 'sqlite' || !self::table($db)) {
            return null;
        }
        // read first: a sign-in at a shop that is not retired writes nothing here; the row is made only when it is missing
        $row = $db->row('SELECT * FROM {' . self::STATE . '} WHERE id = 1');
        if ($row === null) {
            $db->exec('INSERT OR IGNORE INTO {' . self::STATE . '} (id) VALUES (1)');
            $row = $db->row('SELECT * FROM {' . self::STATE . '} WHERE id = 1');
        }

        return $row;
    }

    /** @param array<string, int|string|null> $set column => value (our own column names only) */
    public static function put(object $db, array $set): void
    {
        if ($set === [] || self::state($db) === null) {
            return;
        }
        $parts = [];
        foreach (array_keys($set) as $column) {
            $parts[] = '"' . $column . '" = :' . $column;
        }
        $db->exec('UPDATE {' . self::STATE . '} SET ' . implode(', ', $parts) . ' WHERE id = 1', $set);
    }

    /** Whether the shop file is retired now (the retirement tool's markers are in): never the demo */
    public static function is_retired(object $db): bool
    {
        if (Demo::on() || Staging::on()) { // a staging copy never follows Radiance ID, whatever its copied file says
            return false;
        }
        $row = self::state($db);

        return $row !== null && $row['retired_at'] !== null;
    }

    /** The step in the last signed answer of Radiance ID, from any trusted answer that carries one */
    public static function learn_step(object $db, mixed $step, int $now): void
    {
        if (is_string($step) && in_array($step, RadianceIdDecide::ANSWERED, true)) {
            self::put($db, ['signed_step' => $step, 'signed_step_at' => $now]);
        }
    }

    /** One use counted (counts only): cache, cache_stale, cache_missing or change_wait */
    public static function count(object $db, string $kind): void
    {
        if (!in_array($kind, self::KINDS_COUNTED, true) || self::state($db) === null) {
            return;
        }
        $db->exec('UPDATE {' . self::STATE . '} SET "c_' . $kind . '" = "c_' . $kind . '" + 1 WHERE id = 1');
    }

    /** @return array{cache: int, cache_stale: int, cache_missing: int, change_wait: int} */
    public static function counts(object $db): array
    {
        $row = self::state($db) ?? [];

        return ['cache' => (int) ($row['c_cache'] ?? 0), 'cache_stale' => (int) ($row['c_cache_stale'] ?? 0),
            'cache_missing' => (int) ($row['c_cache_missing'] ?? 0), 'change_wait' => (int) ($row['c_change_wait'] ?? 0)];
    }

    /**
     * What Radiance ID acknowledged (counts() as sent) taken off, never below zero
     * @param array<string, int> $sent
     */
    public static function reported(object $db, array $sent): void
    {
        if (self::state($db) === null) {
            return;
        }
        $db->exec('UPDATE {' . self::STATE . '} SET c_cache = MAX(0, c_cache - :a), c_cache_stale = MAX(0, c_cache_stale - :b),
            c_cache_missing = MAX(0, c_cache_missing - :c), c_change_wait = MAX(0, c_change_wait - :d) WHERE id = 1',
            ['a' => (int) ($sent['cache'] ?? 0), 'b' => (int) ($sent['cache_stale'] ?? 0), 'c' => (int) ($sent['cache_missing'] ?? 0), 'd' => (int) ($sent['change_wait'] ?? 0)]);
    }

    // ---- keys -------------------------------------------------------------------------------------------------------

    public static function key_dir(string $home): string
    {
        return AccessKey::dir($home) . '/' . self::KEY_DIR;
    }

    public static function key_path(string $home, string $slug): string
    {
        return self::key_dir($home) . '/' . $slug . '.key';
    }

    /** The key's id: the first 16 hex of HMAC-SHA256(key, "rpos-iam-cache-key-id-v1") */
    public static function key_id(string $key): string
    {
        return substr(hash_hmac('sha256', self::KEY_ID_LABEL, $key), 0, 16);
    }

    /** The shop's cache key (32 bytes), or null: no file, not a key, or readable by others */
    public static function read_key(string $home, string $slug): ?string
    {
        if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1) {
            return null;
        }
        $path = self::key_path($home, $slug);
        if (!is_file($path) || ((int) @fileperms($path) & 0o077) !== 0) {
            return null;
        }
        $raw = base64_decode(trim((string) @file_get_contents($path)), true);

        return is_string($raw) && strlen($raw) === 32 ? $raw : null;
    }

    /**
     * A new cache key written to its file (0600 in a 0700 folder, never over a file that is there unless $replace: then the
     * old one goes to <slug>.key.old-<time>, kept)
     * @return string|null the key, or null when it could not be written
     */
    public static function make_key(string $home, string $slug, bool $replace = false): ?string
    {
        SupportPass::sodium();
        $dir = self::key_dir($home);
        if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1 || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            return null;
        }
        @chmod(AccessKey::dir($home), 0700);
        @chmod($dir, 0700);
        $path = self::key_path($home, $slug);
        if (file_exists($path)) {
            if (!$replace || !@rename($path, $path . '.old-' . time())) {
                return null;
            }
        }
        $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $old = umask(0077);
        $fh = @fopen($path, 'x');
        $ok = $fh !== false && fwrite($fh, base64_encode($key) . "\n") !== false && fflush($fh);
        if ($fh !== false) {
            fclose($fh);
            if (!$ok) {
                @unlink($path);
            }
        }
        umask($old);

        return $ok && chmod($path, 0600) ? $key : null;
    }

    /** The POS host's seal key pair (crypto_box keypair, 64 bytes), or null: no file, not a pair, or readable by others */
    public static function seal_pair(?string $home = null): ?string
    {
        SupportPass::sodium();
        $home ??= RadianceId::home();
        if ($home === null) {
            return null;
        }
        $path = AccessKey::dir($home) . '/' . self::SEAL_FILE;
        $text = is_file($path) ? (string) @file_get_contents($path) : '';
        $perms = (int) @fileperms($path);
        if ($text === '' || ($perms & 0o077) !== 0) {
            return null;
        }
        $raw = base64_decode(trim($text), true);

        return is_string($raw) && strlen($raw) === 64 ? $raw : null;
    }

    /** A seal key's id: the first 16 hex of the SHA-256 of its public half */
    public static function seal_id(string $pair): string
    {
        return substr(hash('sha256', substr($pair, 32)), 0, 16);
    }

    /**
     * One entry's `secret_sealed` opened: {"hash": string|null, "totp": string|null}, or null when it doesn't open or doesn't parse
     * @return array{hash: ?string, totp: ?string}|null
     */
    public static function open_sealed(mixed $sealed, string $pair): ?array
    {
        SupportPass::sodium();
        $bytes = is_string($sealed) && $sealed !== '' && strlen($sealed) <= RadianceId::MAX_SEALED ? base64_decode($sealed, true) : false;
        $plain = is_string($bytes) ? @sodium_crypto_box_seal_open($bytes, $pair) : false;
        if (!is_string($plain)) {
            return null;
        }
        $data = json_decode($plain, true, 8);
        $plain = '';
        if (!is_array($data) || array_is_list($data) || !array_key_exists('hash', $data) || !(is_string($data['hash']) || $data['hash'] === null)
            || !(is_string($data['totp'] ?? null) || ($data['totp'] ?? null) === null)) {
            return null;
        }

        return ['hash' => $data['hash'], 'totp' => $data['totp'] ?? null];
    }

    // ---- the box ----------------------------------------------------------------------------------------------------

    /**
     * The box's associated data: the contract's lines joined by "\n". Version 2 (the default): the first line `rpos-iam-cache-v2` and
     * `banned` as the thirteenth line after `fp` (§API (Ban) 6); version 1 (a `c1.` box opened only while `banned` is 0): the twelve
     * lines of API (P3) 3 with `rpos-iam-cache-v1`
     * @param array<string, mixed> $row person_id, username, deleted, paused, kind, new_password, password_at, mfa, seq, fp, banned
     */
    public static function aad(string $slug, array $row, int $version = 2): string
    {
        $lines = [
            $version === 1 ? self::BOX_V1 : self::BOX, $slug, (string) (int) $row['person_id'], (string) $row['username'], (string) (int) $row['deleted'], (string) (int) $row['paused'],
            (string) ($row['kind'] ?? ''), (string) $row['new_password'], $row['password_at'] === null ? '' : (string) (int) $row['password_at'],
            (string) (int) $row['mfa'], (string) (int) $row['seq'], (string) $row['fp'],
        ];
        if ($version !== 1) {
            $lines[] = (string) (int) ($row['banned'] ?? 0);
        }

        return implode("\n", $lines);
    }

    /**
     * The secrets in a box for a row. $nonce: the tests' fixed one (24 bytes); never given outside tests
     * @param array<string, mixed> $row
     * @param array{hash: ?string, totp: ?string} $secrets
     */
    public static function seal_box(string $key, string $slug, array $row, array $secrets, ?string $nonce = null): string
    {
        SupportPass::sodium();
        $nonce ??= random_bytes(24);
        $plain = json_encode(['hash' => $secrets['hash'], 'totp' => $secrets['totp'] ?? null], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $box = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, self::aad($slug, $row), $nonce, $key);
        $plain = '';

        return 'c2.' . self::key_id($key) . '.' . base64_encode($nonce . $box);
    }

    /**
     * A row's box opened in memory: its secrets, or null when it doesn't open (another key, another row, an edited column)
     * @param array<string, mixed> $row
     * @return array{hash: ?string, totp: ?string}|null
     */
    public static function open_box(string $key, string $slug, array $row, string $box): ?array
    {
        SupportPass::sodium();
        $parts = explode('.', $box, 3);
        if (count($parts) !== 3 || !in_array($parts[0], ['c1', 'c2'], true) || !hash_equals(self::key_id($key), $parts[1])) {
            return null;
        }
        // a `c1.` box (before the Ban) says nothing of `banned`: it opens with the version-1 lines only while the row's `banned` is 0, so a
        // row an edit marked banned is damaged, never used
        $version = $parts[0] === 'c1' ? 1 : 2;
        if ($version === 1 && (int) ($row['banned'] ?? 0) !== 0) {
            return null;
        }
        $raw = base64_decode($parts[2], true);
        if (!is_string($raw) || strlen($raw) < 24 + 16) {
            return null;
        }
        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, 24), self::aad($slug, $row, $version), substr($raw, 0, 24), $key);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($plain)) {
            return null;
        }
        $data = json_decode($plain, true, 8);
        $plain = '';
        if (!is_array($data) || !(is_string($data['hash'] ?? null) || ($data['hash'] ?? null) === null) || !(is_string($data['totp'] ?? null) || ($data['totp'] ?? null) === null)) {
            return null;
        }

        return ['hash' => $data['hash'] ?? null, 'totp' => $data['totp'] ?? null];
    }

    /** Whether $password is right for a hash of this kind (§API (P3) 3); NULL kind or no hash: never */
    public static function verify(?string $kind, ?string $hash, string $password): bool
    {
        if ($kind === null || $hash === null || $hash === '' || $password === '') {
            return false;
        }

        return match ($kind) {
            'bcrypt', 'argon2id' => password_verify($password, $hash),
            'md5_wrapped' => password_verify(md5($password), $hash),
            default => false,
        };
    }

    /** Whether this PHP can check a hash of the kind (argon2id needs PASSWORD_ARGON2ID) */
    public static function can_check(?string $kind): bool
    {
        return match ($kind) {
            null, 'bcrypt', 'md5_wrapped' => true,
            'argon2id' => defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true),
            default => false,
        };
    }

    // ---- the shop-side limiter whenever the cache answers (amendment B) ---------------------------------------------------------

    public const TRIES = 'rpos_iam_cache_tries';
    /** Wrong tries in WINDOW seconds before the `limited` words: per shop + username, and per shop + address */
    public const TRY_WINDOW = 900;
    public const TRY_LIMIT_USER = 10;
    public const TRY_LIMIT_ADDRESS = 30;

    private static function try_keys(string $username, string $address): array
    {
        return ['u' => mb_substr(mb_strtolower(trim($username)), 0, 160), 'a' => $address !== '' && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : ''];
    }

    /**
     * The minutes to wait (1 to 15) when this username or this address has had too many wrong tries answered by the cache in the last 15
     * minutes (10 for the username, 30 for the address); 0 when not limited
     */
    public static function limited_minutes(object $db, string $username, string $address, int $now): int
    {
        if (!self::has($db, self::TRIES)) {
            return 0;
        }
        $wait = 0;
        foreach (self::try_keys($username, $address) as $kind => $key) {
            if ($key === '') {
                continue;
            }
            $limit = $kind === 'u' ? self::TRY_LIMIT_USER : self::TRY_LIMIT_ADDRESS;
            $rows = $db->select('SELECT at FROM {' . self::TRIES . '} WHERE kind = :k AND name_key = :n AND at > :since ORDER BY at', ['k' => $kind, 'n' => $key, 'since' => $now - self::TRY_WINDOW]);
            if (count($rows) >= $limit) {
                // free again when the oldest try that counts leaves the window
                $left = (int) $rows[count($rows) - $limit]['at'] + self::TRY_WINDOW - $now;
                $wait = max($wait, max(1, min(15, (int) ceil($left / 60))));
            }
        }

        return $wait;
    }

    /** One wrong try answered by the cache, for the username and the address (the old ones trimmed) */
    public static function wrong_try(object $db, string $username, string $address, int $now): void
    {
        if (!self::has($db, self::TRIES)) {
            return;
        }
        $db->exec('DELETE FROM {' . self::TRIES . '} WHERE at < :old', ['old' => $now - 4 * self::TRY_WINDOW]);
        foreach (self::try_keys($username, $address) as $kind => $key) {
            if ($key !== '') {
                $db->exec('INSERT INTO {' . self::TRIES . '} (at, kind, name_key) VALUES (:at, :k, :n)', ['at' => $now, 'k' => $kind, 'n' => $key]);
            }
        }
    }

    /**
     * The cache key rotated locally (tools/iam-retire.php --new-key; the caller holds the sender's lock, so no pull seals rows beside it).
     * In this order, each step leaving the shop with a key file that opens its rows:
     *   1. the new key written to <slug>.key.new (0600);  2. the old key copied to <slug>.key.old-<time> (kept);
     *   3. ONE transaction: every row opened with the old key and sealed with the new one, key_id switched, and the new key file moved
     *      over the old one (an atomic rename) before the commit: a failure anywhere rolls the rows back and leaves the old file.
     * Works with Radiance ID down. A row that does not open (damaged) is left and counted: the next pull repairs it.
     * @return array{0: int, 1: int}|string [rows resealed, rows damaged], or what is true about a failure (nothing changed)
     */
    public static function rotate_key(object $db, string $home, string $slug): array|string
    {
        SupportPass::sodium();
        $old = self::read_key($home, $slug);
        if ($old === null || preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1) {
            return 'there is no cache key file to rotate (nothing changed)';
        }
        $new = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $path = self::key_path($home, $slug);
        $next = $path . '.new';
        $aside = $path . '.old-' . time();
        $umask = umask(0077);
        $written = @file_put_contents($next, base64_encode($new) . "\n") !== false && @chmod($next, 0600);
        umask($umask);
        if (!$written) {
            @unlink($next);

            return 'the new key could not be written (nothing changed: the old key and the old rows are as they were)';
        }
        $umask = umask(0077);
        $kept = !file_exists($aside) && @copy($path, $aside) && @chmod($aside, 0600);
        umask($umask);
        if (!$kept) {
            @unlink($next);

            return 'the old key could not be kept aside (nothing changed: the old key and the old rows are as they were)';
        }
        $count = [0, 0];
        try {
            $db->transaction(static function (object $db) use ($old, $new, $slug, &$count, $next, $path): void {
                foreach ($db->select('SELECT * FROM {' . self::TABLE . '}') as $row) {
                    $secrets = self::open_box($old, $slug, $row, (string) $row['box']);
                    if ($secrets === null) {
                        $count[1]++;
                        continue;
                    }
                    $db->exec('UPDATE {' . self::TABLE . '} SET box = :b WHERE person_id = :p', ['b' => self::seal_box($new, $slug, $row, $secrets), 'p' => (int) $row['person_id']]);
                    $secrets = ['hash' => null, 'totp' => null];
                    $count[0]++;
                }
                self::put($db, ['key_id' => self::key_id($new)]);
                // the new key in place BEFORE the commit: if this fails the rows roll back and the old file is untouched
                if (!@rename($next, $path)) {
                    throw new \RuntimeException('the new key file could not be put in place');
                }
            });
        } catch (\Throwable) {
            // rolled back: the rows and key_id are the old ones. If the rename went through and only the commit failed, the old key is put back
            if (self::read_key($home, $slug) !== $old) {
                @copy($aside, $path);
                @chmod($path, 0600);
            }
            @unlink($next);
            @unlink($aside); // the rotation did not happen: nothing to keep aside

            return 'the rows could not be sealed again or the new key put in place (nothing changed: the old key and the old rows are as they were)';
        }

        return $count;
    }

    // ---- the rows ---------------------------------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public static function row(object $db, int $person_id): ?array
    {
        return self::table($db) ? $db->row('SELECT * FROM {' . self::TABLE . '} WHERE person_id = :p', ['p' => $person_id]) : null;
    }

    /**
     * The live (not deleted) rows with this username, any case
     * @return list<array<string, mixed>>
     */
    public static function by_username(object $db, string $username): array
    {
        return self::table($db) ? $db->select('SELECT * FROM {' . self::TABLE . '} WHERE username = :u COLLATE NOCASE AND deleted = 0', ['u' => $username]) : [];
    }

    public static function rows_count(object $db): int
    {
        return self::table($db) ? (int) $db->value('SELECT COUNT(*) FROM {' . self::TABLE . '}') : 0;
    }

    /**
     * Whether the cache can answer now: the key file is there, its id is the state's key_id, and the cache has rows
     * @return string|null the key, or null (cache missing)
     */
    public static function usable_key(object $db, ?string $home = null): ?string
    {
        $state = self::state($db);
        $home ??= RadianceId::home();
        $slug = RadianceIdCompare::shop();
        if ($state === null || $home === null || $slug === null || (string) $state['key_id'] === '') {
            return null;
        }
        $key = self::read_key($home, $slug);
        if ($key === null || !hash_equals((string) $state['key_id'], self::key_id($key)) || self::rows_count($db) === 0) {
            return null;
        }

        return $key;
    }

    /** Whether a person's cache row says paused or deleted (passkey and Google sign-ins at a retired shop are refused for it) */
    public static function refuses(object $db, int $person_id): ?string
    {
        $row = self::row($db, $person_id);
        if ($row === null) {
            return null;
        }

        return (int) $row['deleted'] === 1 ? 'deleted in Radiance ID' : ((int) $row['paused'] === 1 ? 'paused in Radiance ID' : null);
    }

    // ---- applying what Radiance ID sends -----------------------------------------------------------------------------

    /**
     * An entry's fields checked (§API (P3) 4's shape); false when any is wrong
     * @param array<string, mixed> $e
     */
    public static function entry_ok(array $e): bool
    {
        return is_int($e['seq'] ?? null) && $e['seq'] >= 0 && is_int($e['person'] ?? null) && $e['person'] >= 1
            && is_string($e['username'] ?? null) && $e['username'] !== '' && mb_strlen($e['username']) <= 160
            && is_bool($e['deleted'] ?? null) && is_bool($e['paused'] ?? null) && is_bool($e['mfa'] ?? null)
            && (!array_key_exists('banned', $e) || is_bool($e['banned'])) // IAM Ban: optional (an entry from a Radiance ID before the Ban has none: false)
            && (($e['kind'] ?? null) === null || in_array($e['kind'], self::KINDS, true))
            && in_array($e['new_password'] ?? null, self::NEW_PASSWORD, true)
            && (($e['password_at'] ?? null) === null || (is_int($e['password_at']) && $e['password_at'] >= 0))
            && is_string($e['fp'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $e['fp']) === 1;
    }

    /**
     * One entry put in its row (inside the caller's transaction, no network): replaces the row when its seq is higher, the
     * row is missing or damaged, or $full. $secrets: the entry's opened secret_sealed
     * @param array<string, mixed> $entry the wire entry (person, username, deleted, paused, kind, password_at, new_password, mfa, seq, fp)
     * @param array{hash: ?string, totp: ?string} $secrets
     * @return bool whether the row was written
     */
    public static function apply_entry(object $db, string $slug, string $key, array $entry, array $secrets, int $now, bool $full = false): bool
    {
        $existing = self::row($db, (int) $entry['person']);
        if ($existing !== null && !$full && (int) $entry['seq'] <= (int) $existing['seq'] && self::open_box($key, $slug, $existing, (string) $existing['box']) !== null) {
            return false;
        }
        $row = [
            'person_id' => (int) $entry['person'], 'username' => (string) $entry['username'], 'deleted' => $entry['deleted'] ? 1 : 0, 'paused' => $entry['paused'] ? 1 : 0,
            'kind' => $entry['kind'] ?? null, 'new_password' => (string) $entry['new_password'], 'password_at' => $entry['password_at'] ?? null,
            'mfa' => $entry['mfa'] ? 1 : 0, 'seq' => (int) $entry['seq'], 'fp' => (string) $entry['fp'], 'banned' => ($entry['banned'] ?? false) === true ? 1 : 0,
        ];
        $row['box'] = self::seal_box($key, $slug, $row, $secrets);
        $row['refreshed_at'] = $now;
        $db->exec('INSERT INTO {' . self::TABLE . '} (person_id, username, deleted, paused, banned, kind, new_password, password_at, mfa, seq, fp, box, refreshed_at)
            VALUES (:person_id, :username, :deleted, :paused, :banned, :kind, :new_password, :password_at, :mfa, :seq, :fp, :box, :refreshed_at)
            ON CONFLICT (person_id) DO UPDATE SET username = excluded.username, deleted = excluded.deleted, paused = excluded.paused, banned = excluded.banned, kind = excluded.kind,
            new_password = excluded.new_password, password_at = excluded.password_at, mfa = excluded.mfa, seq = excluded.seq, fp = excluded.fp,
            box = excluded.box, refreshed_at = excluded.refreshed_at', $row);

        return true;
    }

    /**
     * A page of entries applied whole or not at all (§API (P3) 4, "What the shop does with a page"): every secret_sealed
     * opened first (one that doesn't open or parse: nothing of the page is taken, a RuntimeException with no value in it),
     * then ONE local transaction: the rows, the cursor and the time of the pull, the shop following Radiance ID
     * @param array<string, mixed> $answer the trusted pull answer
     * @return array{applied: int, skipped: int}
     */
    public static function apply_page(object $db, string $slug, string $key, string $pair, array $answer, int $now): array
    {
        $entries = $answer['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || !is_int($answer['cursor'] ?? null) || $answer['cursor'] < 0) {
            throw new \RuntimeException('radiance-pos: a pull answer with no entries list or cursor');
        }
        $full = ($answer['full'] ?? false) === true;
        $opened = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !self::entry_ok($entry)) {
                throw new \RuntimeException('radiance-pos: a pull entry that does not parse');
            }
            $secrets = self::open_sealed($entry['secret_sealed'] ?? null, $pair);
            if ($secrets === null) {
                throw new \RuntimeException('radiance-pos: a pull entry whose secret does not open');
            }
            if ($secrets['hash'] === null && ($entry['kind'] ?? null) !== null) {
                throw new \RuntimeException('radiance-pos: a pull entry with a kind and no hash');
            }
            $opened[] = $secrets;
        }
        $applied = 0;
        $db->transaction(static function (object $db) use ($slug, $key, $entries, $opened, $full, $answer, $now, &$applied): void {
            foreach ($entries as $i => $entry) {
                $before = self::row($db, (int) $entry['person']);
                if (self::apply_entry($db, $slug, $key, $entry, $opened[$i], $now, $full)) {
                    $applied++;
                    self::follow($db, $entry, $before, $now);
                    // IAM Ban: an applied entry puts the person on the shop's list of banned people, or takes them off it
                    RadianceIdBans::from_cache($db, (int) $entry['person'], ($entry['banned'] ?? false) === true, $now);
                }
            }
            self::put($db, ['cursor' => max((int) ($answer['cursor']), 0), 'pulled_at' => $now]);
            if (is_string($answer['step'] ?? null)) {
                self::learn_step($db, $answer['step'], $now);
            }
        });
        foreach ($opened as $i => $_) {
            $opened[$i] = ['hash' => null, 'totp' => null];
        }

        return ['applied' => $applied, 'skipped' => count($entries) - $applied];
    }

    /**
     * The shop follows Radiance ID for what both keep (§API (P3) 4 step 4), inside the page's transaction: another username
     * (unless another employee here has it: left and logged), a deletion (the shop's own Delete: grants and Google link
     * removed), the new-password state, and a newer password_at (sets it and ends the person's device tokens, as any
     * password set does). Names and emails stay the shop's. One activity line `iam.followed` says which fields
     * @param array<string, mixed> $entry
     * @param array<string, mixed>|null $before the cache row before this entry (unused for now: the shop's own record is compared)
     */
    public static function follow(object $db, array $entry, ?array $before, int $now): void
    {
        $person = (int) $entry['person'];
        $employee = $db->row('SELECT person_id, username, deleted FROM {employees} WHERE person_id = :p', ['p' => $person]);
        if ($employee === null || Support::is_name((string) $employee['username']) || AccessKey::is_name((string) $employee['username'])) {
            return;
        }
        $fields = [];
        $name = (string) $employee['username'];
        if ($name !== (string) $entry['username']) {
            $taken = (int) $db->value('SELECT COUNT(*) FROM {employees} WHERE username = :u AND person_id != :p', ['u' => (string) $entry['username'], 'p' => $person]) > 0;
            if ($taken) {
                Activity::log($db, 'iam.followed', 'employees', (string) $person, $name . ' · the username in Radiance ID is taken here: left as it is', null, null, 0);
            } else {
                $db->exec('UPDATE {employees} SET username = :u WHERE person_id = :p', ['u' => (string) $entry['username'], 'p' => $person]);
                $fields[] = 'username';
                $name = (string) $entry['username'];
            }
        }
        if ($entry['deleted'] && (int) $employee['deleted'] === 0) {
            $db->exec('DELETE FROM {grants} WHERE person_id = :p', ['p' => $person]);
            $db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = :p', ['p' => $person]);
            if (GoogleLinks::ready($db)) {
                GoogleLinks::unlink($db, $person, 0, 'person_removed', date('Y-m-d H:i:s', $now));
            }
            $fields[] = 'deleted';
        }
        $auth = self::auth_columns($db);
        $at = $entry['password_at'] ?? null;
        if ($at !== null && $auth['password_at'] && (int) $at > (int) (Passkeys::password_at($db, $person) ?? 0)) {
            Passkeys::password_changed($db, $person, (int) $at); // also ends the person's device tokens
            $fields[] = 'password_at';
        }
        if ($auth['new_password_due']) {
            $row = $db->row('SELECT new_password_due' . ($auth['new_password_declined'] ? ', new_password_declined' : ', NULL AS new_password_declined') . ' FROM {rpos_person_auth} WHERE person_id = :p', ['p' => $person]) ?? [];
            $state = ($row['new_password_declined'] ?? null) !== null && (string) $row['new_password_declined'] !== '' ? 'declined'
                : (($row['new_password_due'] ?? null) !== null && (string) $row['new_password_due'] !== '' ? 'due' : 'none');
            if ($state !== $entry['new_password']) {
                $stamp = gmdate('Y-m-d H:i:s', $now);
                $set = match ($entry['new_password']) {
                    'due' => ['due' => $stamp, 'declined' => null],
                    'declined' => ['due' => null, 'declined' => $stamp],
                    default => ['due' => null, 'declined' => null],
                };
                $db->exec('INSERT INTO {rpos_person_auth} (person_id, new_password_due) VALUES (:p, :d) ON CONFLICT (person_id) DO UPDATE SET new_password_due = excluded.new_password_due',
                    ['p' => $person, 'd' => $set['due']]);
                if ($auth['new_password_declined']) {
                    $db->exec('UPDATE {rpos_person_auth} SET new_password_declined = :x WHERE person_id = :p', ['p' => $person, 'x' => $set['declined']]);
                }
                $fields[] = 'new_password';
            }
        }
        if ($fields !== []) {
            Activity::log($db, 'iam.followed', 'employees', (string) $person, $name . ' · ' . implode(', ', $fields), null, null, 0);
        }
    }

    /**
     * Which of rpos_person_auth's columns the shop file has
     * @return array{password_at: bool, new_password_due: bool, new_password_declined: bool}
     */
    private static function auth_columns(object $db): array
    {
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
        $names = array_map('strval', array_column($db->select('SELECT name FROM pragma_table_info(:t)', ['t' => $prefix . 'rpos_person_auth']), 'name'));

        return ['password_at' => in_array('password_at', $names, true), 'new_password_due' => in_array('new_password_due', $names, true),
            'new_password_declined' => in_array('new_password_declined', $names, true)];
    }

    /**
     * The nightly check's list: every row as [person_id, seq, fp]; a row whose box doesn't open (damaged) goes with fp ""
     * @return list<array{0: int, 1: int, 2: string}>
     */
    public static function check_list(object $db, string $slug, string $key): array
    {
        $out = [];
        foreach ($db->select('SELECT * FROM {' . self::TABLE . '} ORDER BY person_id') as $row) {
            $opened = self::open_box($key, $slug, $row, (string) $row['box']);
            $out[] = [(int) $row['person_id'], (int) $row['seq'], $opened === null ? '' : (string) $row['fp']];
        }

        return $out;
    }

    /** Whether the nightly check is due: the first run after 02:00 (Asia/Manila), or the last one is over 24 hours old */
    public static function check_due(object $db, int $now): bool
    {
        $state = self::state($db);
        if ($state === null) {
            return false;
        }
        $sent = (int) $state['check_sent_at'];
        if ($now - $sent >= self::CHECK_EVERY) {
            return true;
        }
        $day = new \DateTimeImmutable('@' . $now);
        $day = $day->setTimezone(new \DateTimeZone('Asia/Manila'))->setTime(2, 0);

        return $now >= $day->getTimestamp() && $sent < $day->getTimestamp();
    }

    /**
     * Whether the last passed check is over 7 days old (the cache still answers: counted as stale). A cache never checked is
     * stale from the day it was retired
     */
    public static function stale(object $db, int $now): bool
    {
        $state = self::state($db);
        if ($state === null) {
            return false;
        }
        $last = max((int) $state['checked_at'], (int) $state['retired_at']);

        return $last > 0 && $now - $last > self::STALE;
    }
}
