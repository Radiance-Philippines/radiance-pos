<?php
namespace Radiance;

/**
 * A shop's passkeys (migrations/0046; core/Passkey checks them; radiance-pos-apps docs/PASSKEYS.md): a person's list,
 * one added (the password asked again first: the owner's answer) or removed (each in the activity log: passkey.added,
 * passkey.removed), and a sign-in with one, the web's (modules/login) and a paired device's (sync/passkey) alike, under
 * the password's own rules (core/Auth: the shop open, the person not deleted, not Radiance support, not an access key).
 * The person is named first (the owner's dialog: "Username, then fingerprint"; a device's person tile), so only their
 * passkeys in this shop are offered; on the web a username the shop doesn't have, or someone without a passkey, gets
 * the same shape of answer (decoys()). Also each person's random user handle and the date of their password
 * (password_at): a password set, or their last passkey removed, ends their tokens on every device.
 */
final class Passkeys
{
    public const NAME_MAX = 60;
    /** a device's open challenges at most (older ones are dropped) */
    public const OPEN_CHALLENGES = 10;

    /** @return list<array{passkey_id: int, name: string, alg: int, synced: bool, created_at: string, last_used_at: ?string}> the person's passkeys */
    public static function of(object $db, int $person_id): array
    {
        return array_map(static fn (array $r): array => ['passkey_id' => (int) $r['passkey_id'], 'name' => (string) $r['name'], 'alg' => (int) $r['alg'], 'synced' => (int) $r['synced'] === 1,
            'created_at' => (string) $r['created_at'], 'last_used_at' => $r['last_used_at'] !== null ? (string) $r['last_used_at'] : null],
            $db->select('SELECT passkey_id, name, alg, synced, created_at, last_used_at FROM {rpos_passkeys} WHERE person_id = :p AND removed_at IS NULL ORDER BY passkey_id', ['p' => $person_id]));
    }

    /** @return list<string> the person's credential ids (base64url) */
    public static function ids(object $db, int $person_id): array
    {
        return array_map('strval', array_column($db->select('SELECT credential_id FROM {rpos_passkeys} WHERE person_id = :p AND removed_at IS NULL ORDER BY passkey_id', ['p' => $person_id]), 'credential_id'));
    }

    /** One credential id that looks like a real one, the same each time for a shop and a username: for no passkey */
    public static function decoys(string $shop, string $username): array
    {
        return [Passkey::b64url(hash_hmac('sha256', 'rpos-passkey-decoy|' . mb_strtolower(trim($username)), 'rpos|' . $shop . '|' . __DIR__, true))];
    }

    /** The person's user handle here: 32 random bytes (base64url), made the first time, never their id */
    public static function handle(object $db, int $person_id): string
    {
        $handle = $db->value('SELECT user_handle FROM {rpos_person_auth} WHERE person_id = :p', ['p' => $person_id]);
        if (is_string($handle) && $handle !== '') {
            return $handle;
        }
        $handle = Passkey::b64url(random_bytes(32));
        $db->exec('INSERT INTO {rpos_person_auth} (person_id, user_handle) VALUES (:p, :h) ON CONFLICT (person_id) DO UPDATE SET user_handle = excluded.user_handle WHERE user_handle IS NULL',
            ['p' => $person_id, 'h' => $handle]);

        return (string) $db->value('SELECT user_handle FROM {rpos_person_auth} WHERE person_id = :p', ['p' => $person_id]);
    }

    /** When the person's password was last set (unix seconds), null before migration 0046 kept it */
    public static function password_at(object $db, int $person_id): ?int
    {
        $at = $db->value('SELECT password_at FROM {rpos_person_auth} WHERE person_id = :p', ['p' => $person_id]);

        return is_string($at) && $at !== '' ? (int) strtotime($at) : null;
    }

    /**
     * A password set: its date kept, and the person's tokens on every device ended (they sign in online again). A new
     * password asked of them (core/NewPassword, migrations/0049) is answered by it, whichever way it was set
     */
    public static function password_changed(object $db, int $person_id, int $now): void
    {
        NewPassword::done($db, $person_id);
        if (!self::ready($db)) {
            return; // a shop file before migrations 0041 / 0046 (and the tests' small shops): nothing to keep yet
        }
        $db->exec('INSERT INTO {rpos_person_auth} (person_id, password_at) VALUES (:p, :at) ON CONFLICT (person_id) DO UPDATE SET password_at = excluded.password_at',
            ['p' => $person_id, 'at' => date('Y-m-d H:i:s', $now)]);
        self::end_tokens($db, $person_id, $now);
    }

    /** Whether $password is the person's own (the password asked again before a passkey is added) */
    public static function password_ok(object $db, int $person_id, string $password, ?int $now = null): bool
    {
        // a signed-in session can't guess its person's password without end (Aikido: Missing Rate Limiting): after WRONG_MAX
        // wrong ones in WRONG_WINDOW, none is checked until the window moves on. Counted in the session: whoever sits at an
        // open session can't make another without the password they are guessing
        $now ??= time();
        $key = 'rpos_password_wrong_' . $person_id;
        $wrong = array_values(array_filter((array) ($_SESSION[$key] ?? []), static fn ($at): bool => is_int($at) && $at > $now - self::WRONG_WINDOW));
        if ($password === '' || count($wrong) >= self::WRONG_MAX) {
            return false;
        }
        $ok = self::password_matches($db, $person_id, $password);
        if ($ok) {
            unset($_SESSION[$key]); // the right one: the person is who they say, the count starts again
        } else {
            $wrong[] = $now;
            $_SESSION[$key] = $wrong;
        }

        return $ok;
    }

    /** Wrong passwords asked again that a person may type in WRONG_WINDOW seconds */
    public const WRONG_MAX = 5;
    public const WRONG_WINDOW = 900;

    private static function password_matches(object $db, int $person_id, string $password): bool
    {
        // P3a (#366): at a Retired shop the employees hold a marker: Radiance ID answers (purpose confirm), its cache when it can't
        if (RadianceIdCache::is_retired($db)) {
            return RadianceIdRetired::confirm($db, $person_id, $password);
        }
        $row = $db->row('SELECT password, hash_version FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $person_id]);
        if ($row === null) {
            return false;
        }

        // the sign-in's own check (core/Auth::matches): bcrypt, the old md5, or the md5 wrapped in bcrypt
        return Auth::matches($row, $password);
    }

    /**
     * A passkey kept (Passkey::register's answer): its name trimmed (or "Passkey n"), the activity line
     * @param array{credential_id: string, public_key: string, alg: int, sign_count: int, aaguid: string, synced?: bool} $made
     * @return int|null its id; null when the credential is already here
     */
    public static function add(object $db, int $person_id, array $made, string $name, string $now): ?int
    {
        if ($db->value('SELECT passkey_id FROM {rpos_passkeys} WHERE credential_id = :c', ['c' => $made['credential_id']]) !== null) {
            return null;
        }
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, self::NAME_MAX);
        if ($name === '') {
            $name = Lang::line('rpos_passkey_name_default', (string) (count(self::of($db, $person_id)) + 1));
        }

        return $db->transaction(static function (object $db) use ($person_id, $made, $name, $now): int {
            $id = (int) $db->insert('rpos_passkeys', ['person_id' => $person_id, 'credential_id' => $made['credential_id'], 'public_key' => $made['public_key'], 'alg' => $made['alg'],
                'sign_count' => $made['sign_count'], 'aaguid' => $made['aaguid'], 'synced' => !empty($made['synced']) ? 1 : 0, 'name' => $name, 'created_at' => $now]);
            Activity::log($db, 'passkey.added', 'rpos_passkeys', (string) $id, $name, null, null, $person_id);

            return $id;
        });
    }

    /**
     * One of the person's passkeys removed (never deleted): false when it isn't theirs or is gone already. Their last
     * one gone, their device tokens end too (a lost phone)
     */
    public static function remove(object $db, int $person_id, int $passkey_id, string $now): bool
    {
        $name = $db->value('SELECT name FROM {rpos_passkeys} WHERE passkey_id = :id AND person_id = :p AND removed_at IS NULL', ['id' => $passkey_id, 'p' => $person_id]);
        if ($name === null) {
            return false;
        }
        $db->transaction(static function (object $db) use ($person_id, $passkey_id, $name, $now): void {
            $db->update('rpos_passkeys', ['removed_at' => $now, 'removed_by' => $person_id], 'passkey_id = :id', ['id' => $passkey_id]);
            Activity::log($db, 'passkey.removed', 'rpos_passkeys', (string) $passkey_id, (string) $name, null, null, $person_id);
            if (self::ids($db, $person_id) === []) {
                self::end_tokens($db, $person_id, (int) strtotime($now));
            }
        });

        return true;
    }

    /**
     * A sign-in with one of the person's passkeys: the assertion checked (Passkey::verify) against theirs alone and their
     * user handle, the counter and the last use kept
     * @return array{ok: bool, error: ?string, name?: string, banned?: true}
     */
    public static function sign_in(object $db, int $person_id, array $assertion, string $challenge, string $rp_id, array $origins, string $now): array
    {
        // P3a (#366): at a Retired shop a person whose cache row says paused or deleted is refused, in the same words as any
        // refusal (the shop keeps checking the passkey itself until P3b); a pause reaches the cache within a minute
        if ($person_id > 0 && RadianceIdCache::is_retired($db)) {
            $why = RadianceIdCache::refuses($db, $person_id);
            if ($why !== null) {
                return ['ok' => false, 'error' => $why];
            }
        }
        $assertion = Passkey::flat($assertion);
        $id = is_string($assertion['id'] ?? null) ? $assertion['id'] : '';
        $row = $person_id > 0 && $id !== ''
            ? $db->row('SELECT passkey_id, public_key, alg, sign_count, name FROM {rpos_passkeys} WHERE credential_id = :c AND person_id = :p AND removed_at IS NULL', ['c' => $id, 'p' => $person_id])
            : null;
        if ($row === null) {
            return ['ok' => false, 'error' => 'unknown'];
        }
        $check = Passkey::verify($assertion, $challenge, $rp_id, $origins, (string) $row['public_key'], (int) $row['alg'], (int) $row['sign_count'], self::handle($db, $person_id));
        if (!$check['ok']) {
            return ['ok' => false, 'error' => $check['error']];
        }
        // IAM Ban (#368): once the assertion has checked, a person on the shop's list of banned people is refused at every step (the callers
        // show the plain refusal); never before the check, so a username typed on the passkey page tells nobody anything
        if (RadianceIdBans::has($db, $person_id)) {
            return ['ok' => false, 'error' => 'banned in Radiance ID', 'banned' => true];
        }
        $db->update('rpos_passkeys', ['sign_count' => $check['sign_count'], 'last_used_at' => $now], 'passkey_id = :id', ['id' => (int) $row['passkey_id']]);

        return ['ok' => true, 'error' => null, 'name' => (string) $row['name']];
    }

    /**
     * A challenge given to a device (sync/passkey, sync/passkeys): kept hashed, at most OPEN_CHALLENGES open a device,
     * good for Passkey::CHALLENGE_SECONDS
     */
    public static function challenge_for(object $db, string $purpose, int $device_id, int $person_id, int $now): string
    {
        $challenge = Passkey::challenge();
        $db->transaction(static function (object $db) use ($challenge, $purpose, $device_id, $person_id, $now): void {
            $db->exec('DELETE FROM {rpos_passkey_challenges} WHERE expires_at < :old', ['old' => $now - 86400]);
            $open = array_column($db->select('SELECT challenge_hash FROM {rpos_passkey_challenges} WHERE device_id = :d AND used_at IS NULL AND expires_at >= :now ORDER BY created_at DESC, rowid DESC',
                ['d' => $device_id, 'now' => $now]), 'challenge_hash');
            foreach (array_slice($open, self::OPEN_CHALLENGES - 1) as $hash) {
                $db->exec('UPDATE {rpos_passkey_challenges} SET used_at = :now WHERE challenge_hash = :h', ['now' => $now, 'h' => $hash]);
            }
            $db->insert('rpos_passkey_challenges', ['challenge_hash' => hash('sha256', $challenge), 'purpose' => $purpose, 'device_id' => $device_id, 'person_id' => $person_id,
                'created_at' => $now, 'expires_at' => $now + Passkey::CHALLENGE_SECONDS]);
        });

        return $challenge;
    }

    /**
     * A challenge taken back, once: marked used FIRST, then read; null when it isn't this device's, isn't for this, is
     * used or too old
     * @return int|null the person it was given for
     */
    public static function take_challenge(object $db, string $challenge, string $purpose, int $device_id, int $now): ?int
    {
        if ($challenge === '') {
            return null;
        }
        $hash = hash('sha256', $challenge);
        $taken = $db->exec('UPDATE {rpos_passkey_challenges} SET used_at = :now WHERE challenge_hash = :h AND purpose = :p AND device_id = :d AND used_at IS NULL AND expires_at >= :now',
            ['now' => $now, 'h' => $hash, 'p' => $purpose, 'd' => $device_id]);
        if ($taken !== 1) {
            return null;
        }

        return (int) $db->value('SELECT person_id FROM {rpos_passkey_challenges} WHERE challenge_hash = :h', ['h' => $hash]);
    }

    /** Whether the shop file has the tables these need (migrations 0041 and 0046) */
    private static function ready(object $db): bool
    {
        if (!method_exists($db, 'driver') || $db->driver() !== 'sqlite') {
            return false; // passkeys and the devices are the SQLite shops'
        }
        $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';

        return (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN (:a, :b)", ['a' => $prefix . 'rpos_person_auth', 'b' => $prefix . 'rpos_device_people']) === 2;
    }

    /** A banned person's tokens on every device ended now (core/RadianceIdBans); nothing for a shop file without the device tables */
    public static function end_device_tokens(object $db, int $person_id, int $now): void
    {
        if (self::ready($db)) {
            self::end_tokens($db, $person_id, $now);
        }
    }

    /** The person's tokens on every device ended now */
    private static function end_tokens(object $db, int $person_id, int $now): void
    {
        $db->exec('UPDATE {rpos_device_people} SET revoked_at = :now WHERE person_id = :p AND revoked_at IS NULL', ['now' => $now, 'p' => $person_id]);
    }
}
