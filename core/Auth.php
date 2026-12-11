<?php
namespace Radiance;

/**
 * Signing in with the shop's own employees ({employees}):
 * - the username must belong to an employee who is not deleted;
 * - hash_version 2 is password_verify (bcrypt); hash_version 1 is the old md5 and 3 that md5 wrapped in bcrypt
 *   (password_hash over the stored md5: owner, 2026-11-10, "Oo, i-wrap"; wrap_md5), and a correct password of either is
 *   upgraded to password_hash on the spot (hash_version 2). No shop file had an md5 left when version 3 came in (a
 *   count of all 24); the wrap is for a shop that arrives from the old system later (tools/import-mysql.php);
 * - while the subscription is off (app_config application_status != 1) nobody signs in here; so too while the admin
 *   has the shop on maintenance, closed, or on a balance past its due date (core/ShopMode). Radiance support gets in
 *   through its pass from the admin (modules/sso), which these switches never stop.
 * - Radiance support ("super", core/Support) never signs in with a password (#124; owner, 2026-10-26: "super seperate
 *   account from their db"), and the sign-in page answers it exactly as a name that is not in the shop, in the same
 *   words and the same time, under any spelling (owner, 2026-10-27: "do not mention those things just say user not
 *   found / normal login"). So is an access key's own employee (#213, core/AccessKey): only its key signs it in.
 * Security: reCAPTCHA, when the shop turns it on, is checked BEFORE the password is accepted, so a failed
 * reCAPTCHA never leaves a session.
 */
final class Auth
{
    public const OK = 'ok';
    public const BAD_LOGIN = 'login_invalid_username_and_password';
    public const UNPAID = 'unpaid';
    public const BAD_CAPTCHA = 'login_invalid_captcha';
    /** the shop is on maintenance or closed from the admin (core/ShopMode): only Radiance support, from the admin */
    public const STOPPED = 'stopped';
    /** P3a (#366): a Retired shop whose Radiance ID and cache could not check anyone: the language key of "try again in a few minutes" */
    public const SIGNIN_LATER = 'rpos_iam_signin_later';
    /** P3a: Radiance ID says too many tries: the language key of "Too many tries. Try again in %1 minutes." (wait() has the minutes) */
    public const LIMITED = 'rpos_iam_limited';
    /** IAM Ban (#368): the owner banned this person in Radiance ID, and their password was right: the language key (rpos_iam) of the plain refusal */
    public const BANNED = 'rpos_iam_banned';
    /** @var string|null how the last attempt was decided, when Radiance ID had a part in it: see how() */
    private static ?string $how = null;
    /** @var int the minutes Radiance ID said to wait (LIMITED) */
    private static int $wait = 0;
    /** @var string|null timing_hash() once made or read in this request */
    private static ?string $timing_hash = null;

    /** The longest password bcrypt reads whole (bytes): password_hash ignores the rest */
    public const BCRYPT_MAX = 72;

    /** The sign-in page's words for a session ended because its employee was deleted (modules/guard) */
    public const GONE = 'login_account_gone';

    /**
     * Whether a signed-in session's employee is gone (deleted, or no longer there): the guard ends that session at its
     * next request (Aikido, Improper Authentication). Radiance support, support viewing as someone and an access key's
     * holder are checked by their own rules (core/Support, core/AccessKey), never here. One primary-key read.
     * @param array<string, mixed> $session
     */
    public static function session_gone(object $db, array $session): bool
    {
        $person = (int) ($session['rpos_person_id'] ?? 0);
        if ($person <= 0 || isset($session[Support::SESSION]) || isset($session[AccessKey::SESSION]) || Support::viewing($session) > 0) {
            return false;
        }

        return $db->value('SELECT 1 FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $person]) === null;
    }

    /**
     * A hash of a random value nobody kept, made the way real passwords are (PASSWORD_DEFAULT, the same cost), never a
     * credential: password_verify() against it only spends the time of a real check, so an unknown name, a refused name
     * or a missing hash answers as slowly as a wrong password. Made once per shop and kept in its cache folder (one
     * hash's time on the first use), made again when PHP's default cost changes; no hash is written in the code.
     */
    public static function timing_hash(): string
    {
        if (self::$timing_hash !== null && !password_needs_rehash(self::$timing_hash, PASSWORD_DEFAULT)) {
            return self::$timing_hash;
        }
        $file = defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR . '/cache/timing-hash' : null;
        $kept = $file !== null && is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if ($kept !== '' && password_get_info($kept)['algo'] !== null && !password_needs_rehash($kept, PASSWORD_DEFAULT)) {
            return self::$timing_hash = $kept;
        }
        $made = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        if ($file !== null && is_dir(dirname($file)) && @file_put_contents($file . '.tmp', $made, LOCK_EX) !== false) {
            @chmod($file . '.tmp', 0600);
            @rename($file . '.tmp', $file);
        }

        return self::$timing_hash = $made;
    }

    /** The minutes to wait after a LIMITED refusal (Radiance ID's `retry_after`, at most 15) */
    public static function wait(): int
    {
        return self::$wait;
    }

    /**
     * What Radiance ID had to do with the last attempt (#360, core/RadianceIdDecide): "Radiance ID", "local fallback
     * (behind|disagree|limited|unreachable|throttled)", "paused in Radiance ID", "refused (shop says no)"; null as today.
     * Words only, never a password or a hash. The callers add it to their activity line
     */
    public static function how(): ?string
    {
        return self::$how;
    }

    /**
     * @param object $db modules/db Db
     * @param string $device where the sign-in comes from, for Radiance ID's check: web, windows or android
     * @param callable|null $captcha fn(string $response): bool, called only when the shop turned reCAPTCHA on
     * @return array{0: string, 1: int} [result, person_id]
     */
    public static function attempt(object $db, string $username, string $password, ?callable $captcha = null, string $captcha_response = '', string $device = 'web'): array
    {
        self::$how = null;
        $username = trim($username);
        if ($username === '' || $password === '') {
            return [self::BAD_LOGIN, 0];
        }
        $closed = self::gate();
        if ($closed !== null) {
            return [$closed, 0];
        }
        if (AppConfig::enabled('turnstile_enable') && ($captcha === null || !$captcha($captcha_response))) {
            return [self::BAD_CAPTCHA, 0];
        }

        // P3a (#366): at a Retired shop the employees hold a marker, never a hash: Radiance ID decides alone and its encrypted cache
        // answers only when it gives no signed decision (core/RadianceIdRetired). Radiance support's and an access key's names are never asked
        if (RadianceIdDecide::plan($db) === RadianceIdDecide::PLAN_RETIRED) {
            Lang::load('rpos_iam');
            if (Support::is_name($username) || AccessKey::is_name($username)) {
                password_verify($password, self::timing_hash());

                return [self::BAD_LOGIN, 0];
            }
            [$answer, $person, self::$how, self::$wait] = RadianceIdRetired::sign_in($db, $username, $password, $device);

            return match ($answer) {
                RadianceIdRetired::IN => [self::OK, $person],
                RadianceIdRetired::LATER => [self::SIGNIN_LATER, 0],
                RadianceIdRetired::LIMITED => [self::LIMITED, 0],
                RadianceIdRetired::BANNED => [self::BANNED, 0],
                default => [self::BAD_LOGIN, 0],
            };
        }
        self::$wait = 0;
        $row = self::row($db, $username);
        $person_id = $row === null ? 0 : (int) $row['person_id'];
        $version = $row !== null && in_array((int) $row['hash_version'], [1, 2, 3], true) ? (int) $row['hash_version'] : null; // as it is before any upgrade below
        if ($row === null) {
            password_verify($password, self::timing_hash()); // a real bcrypt hash of a random value: an unknown name takes as long as a wrong password
        }
        $local = $row !== null && self::matches($row, $password); // the shop's own check ALWAYS runs
        // P2 (#360): at a shop whose RADIANCE_ID is decide, Radiance ID is asked too and the table of core/RadianceIdDecide
        // applies (the shop's no decides a mismatch). Never for Radiance support or an access key's name
        $plan = RadianceIdDecide::plan($db);
        $let_in = $local;
        if ($plan === RadianceIdDecide::PLAN_ASK && !Support::is_name($username) && !AccessKey::is_name($username)) {
            [$let_in, self::$how] = RadianceIdDecide::judge($db, $username, $password, $local, $person_id, $version, $device);
        }
        // IAM Ban (#368, §API (Ban) 7): at Shadow, and at Decides while Radiance ID is skipped, a person on the shop's list is refused. At Decides
        // judge() has decided it (a signed `banned` answer, or the list when nothing lifted it); the words are the plain refusal only when the
        // password is right (the shop's own check), else a wrong password's
        $banned = self::$how === RadianceIdDecide::HOW_BANNED
            || ($plan !== RadianceIdDecide::PLAN_ASK && !Support::is_name($username) && !AccessKey::is_name($username) && RadianceIdBans::has($db, $person_id));
        if ($banned) {
            $let_in = false;
            self::$how = RadianceIdDecide::HOW_BANNED;
            if ($local) {
                Lang::load('rpos_iam');

                return [self::BANNED, 0]; // no compare: a refusal for a ban sends none (as reCAPTCHA's)
            }
        }
        // the P1 compare is sent at every plan (the PM's contract, 2026-11-16: a mismatch goes as `denied`, so the admin counts
        // the wrong try); record() queues nothing while the shop's switch is off
        $compares = true;
        if (!$let_in) {
            if ($compares) {
                // an unknown name is "denied", no version (#321 step 6); it never waits for it
                RadianceIdCompare::record($db, $username, $password, 'denied', $version);
            }

            return [self::BAD_LOGIN, 0];
        }
        // the old md5 (1) or the md5 wrapped (3): stored as password_hash now, on the spot. Not a password over bcrypt's 72
        // bytes (bcrypt reads only those: a longer one would then let in anyone with its start; it stays as it is, Aikido),
        // and only over the very hash just checked: a password changed meanwhile (another request) is never put back
        if ((string) $row['hash_version'] !== '2' && strlen($password) <= self::BCRYPT_MAX) {
            $upgrade = static fn (object $db): int => $db->update('employees', ['password' => password_hash($password, PASSWORD_DEFAULT), 'hash_version' => 2],
                'person_id = :id AND password = :was AND hash_version = :version', ['id' => $person_id, 'was' => (string) $row['password'], 'version' => (int) $row['hash_version']]);
            if (RadianceIdOutbox::on($db)) {
                // and Radiance ID's copy with it, in one transaction (#321: a password_set, while the shop's switch is on)
                $db->transaction(static function (object $db) use ($upgrade, $person_id): void {
                    $mirrored = RadianceIdOutbox::snapshot($db, $person_id);
                    $upgrade($db);
                    RadianceIdOutbox::changed($db, $person_id, $mirrored, time());
                });
            } else {
                $upgrade($db);
            }
        }
        if ($compares) {
            RadianceIdCompare::record($db, $username, $password, 'ok', $version); // #321 step 6: queued, sent after the answer; never throws
        }

        return [self::OK, $person_id];
    }

    /**
     * Whether $password is the one an employees row keeps, by its hash_version: 2 bcrypt, 1 the old md5, 3 the old md5
     * wrapped in bcrypt (wrap_md5); any other (0: a device copy's blank, core/Sync/Copy) matches nothing. The sign-in and
     * the password asked again (core/Passkeys::password_ok) both check here
     * @param array<string, mixed> $row with password and hash_version
     */
    public static function matches(array $row, string $password): bool
    {
        $stored = (string) ($row['password'] ?? '');
        if ($password === '' || $stored === '') {
            return false;
        }

        return match ((string) ($row['hash_version'] ?? '')) {
            '2' => password_verify($password, $stored),
            '3' => password_verify(md5($password), $stored),
            '1' => hash_equals($stored, md5($password)),
            default => false,
        };
    }

    /**
     * Every md5 password (hash_version 1) in a shop file wrapped as bcrypt over the stored md5 (hash_version 3), in one
     * transaction (owner, 2026-11-10: "Oo, i-wrap"): no shop file keeps a bare md5. The person's first right sign-in
     * then stores password_hash (2). tools/import-mysql.php runs it on a shop arriving from the old system, after its
     * row-for-row check against MySQL. Never prints or logs a password or a hash; an empty one (no password) is left
     * as it is
     * @return int the rows wrapped
     */
    public static function wrap_md5(\PDO $pdo): int
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $rows = $pdo->query("SELECT person_id, password FROM employees WHERE CAST(hash_version AS TEXT) = '1' AND password <> ''")->fetchAll(\PDO::FETCH_ASSOC);
            $set = $pdo->prepare("UPDATE employees SET password = ?, hash_version = 3 WHERE person_id = ? AND CAST(hash_version AS TEXT) = '1'");
            foreach ($rows as $row) {
                $set->execute([password_hash(strtolower((string) $row['password']), PASSWORD_DEFAULT), (int) $row['person_id']]);
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }

        return count($rows);
    }

    /**
     * Whether the shop takes a sign-in now: null, or why not (UNPAID: the subscription off or a balance past its due;
     * STOPPED: maintenance or a ban, core/ShopMode). A passkey's sign-in (core/Passkeys) asks it as the password does
     */
    public static function gate(): ?string
    {
        if (AppConfig::get('application_status', '1') != '1') {
            return self::UNPAID;
        }
        // the admin's switches (core/ShopMode): maintenance and a ban let nobody sign in here; nor does a balance past its due
        $mode = ShopMode::current();
        if (ShopMode::stop($mode) !== null) {
            return self::STOPPED;
        }
        if (ShopMode::overdue($mode, date('Y-m-d'))) {
            return self::UNPAID;
        }

        return null;
    }

    /** The person a typed username names who signs in by themselves (a passkey's too): 0 for anyone else */
    public static function person(object $db, string $username): int
    {
        $row = self::row($db, trim($username));

        return $row !== null ? (int) $row['person_id'] : 0;
    }

    /**
     * The employee a username names who may sign in here, null for anyone else: not deleted, not Radiance support
     * (#124: only its pass from the admin), not an access key's own employee (#213: only its key)
     * @return array<string, mixed>|null
     */
    private static function row(object $db, string $username): ?array
    {
        if ($username === '') {
            return null;
        }
        $row = $db->row('SELECT person_id, username, password, hash_version FROM {employees} WHERE username = :u AND deleted = 0 LIMIT 1', ['u' => $username]);
        // "super" (Radiance support, #124) has no password and is answered exactly as a name that is not here: the same
        // words and the same time (owner, 2026-10-27: "do not mention those things just say user not found / normal
        // login"); it signs in only with a pass from the admin (modules/sso)
        if ($row !== null && (Support::is_name($username) || Support::is_name((string) ($row['username'] ?? '')))) {
            $row = null;
        }
        // an access key's own employee (#213, core/AccessKey) has no password either: only its key signs it in
        if ($row !== null && (AccessKey::is_name($username) || AccessKey::is_name((string) ($row['username'] ?? '')))) {
            $row = null;
        }

        return $row;
    }
}
