<?php
namespace Radiance;

/**
 * Radiance ID decides the password at sign-in, P2 (radiance-pos #360; migrations/0060; radianceph docs/IAM.md §4.17,
 * §4.19 and §API (P2); owner, 2026-11-16: "Radiance ID na ang magdedesisyon": no button, the SAME login screen, a local
 * fallback so nobody is ever stuck; /test first, then JVM; "Local pa rin ang demo").
 *
 * - The per-shop switch is the shop's .env RADIANCE_ID: `off` (or nothing), `shadow` (P1: the shop decides, Radiance ID
 *   is compared with behind the scenes) or `decide` (everything shadow does, and Radiance ID decides the password). The
 *   demo is `off` in code, whatever its .env says. The effective step is the LOWER of this and the owner's step in IAM >
 *   Shops, which Radiance ID says in every signed answer (`step`, kept in rpos_iam_decide): either side stepping back
 *   takes effect at the next sign-in. An unsigned answer never changes it (core/RadianceId trusts none).
 * - At a sign-in on a shop that decides (core/Auth::attempt), judge() runs the table of §4.19 with ONE change, the owner's
 *   (2026-11-16, "2 with throttling"): when Radiance ID says yes but the shop's own record says no, the SHOP's no decides.
 *     RID `yes`, current  | shop yes | in, "Radiance ID"
 *     RID `yes`, current  | shop no  | REFUSED: counted (local_no), throttled, logged, the shop marked out of step, the
 *                                      person's current hash queued again for Radiance ID
 *     RID `no`, current   | shop yes | in on the shop's record, "local fallback (disagree)": counted, the hash queued again
 *     RID `no`, current   | shop no  | refused, as today
 *     RID yes or no, behind | shop decides | "local fallback (behind)": expected after a change not yet sent
 *     RID `paused`        | -        | refused, the same words as a wrong password, "paused in Radiance ID"
 *     RID `limited`       | shop decides | "local fallback (limited)"
 *     no answer in 3 s, an error, not_imported, not_set_up, unsigned or badly signed | shop decides |
 *                                      "local fallback (unreachable)"; 3 in a row: Radiance ID is skipped for 60 seconds
 *   The compare of P1 (iam/shadow/compare) is KEPT for every password sign-in on a decide shop too (the PM's contract,
 *   2026-11-16): the shop's answer, so a mismatch goes as `denied` and the admin counts the wrong try.
 *   The shop's own check ALWAYS runs (one bcrypt), so every disagreement is counted. The shop's record lets in everyone it
 *   lets in today at every row but `paused` (the owner's own action) and the owner's mismatch rule.
 * - Throttle: 5 mismatches for one username in 15 minutes and Radiance ID is not asked about that name's shop-no for 15
 *   minutes (the shop's no stands, so it can never be a lockout): the loop of a wrong copy at Radiance ID costs one more
 *   request, not a flood. Never permanent. A shop yes is still asked, so a person Radiance ID paused stays out (Aikido).
 * - Never slower than today when Radiance ID is down: a check waits 3 seconds at most (core/RadianceId TIMEOUTS), and 3
 *   failures in a row skip Radiance ID for 60 seconds. Never a password, a hash or a sealed value in a log, a count, a
 *   file or an exception's message: the password is sealed at once, the log lines hold a name and a few words.
 * - The counts of fallbacks (unreachable, behind, disagree, limited, and local_no) go to Radiance ID
 *   on every changes batch (tools/iam-send.php): counts only. The step, the heartbeat time, the failures and the counts
 *   live in rpos_iam_decide, one row, so every request of the shop sees the same.
 * Tests: tests/RadianceIdDecideTest.php, tests/RadianceIdDecideHttpTest.php.
 */
final class RadianceIdDecide
{
    public const OFF = 'off';
    /** the owner's step in IAM when Radiance ID only keeps a copy and says nothing: ranks with off (the PM's contract, 2026-11-16) */
    public const LOCAL = 'local';
    public const SHADOW = 'shadow';
    public const DECIDE = 'decide';
    /** P3a (#366): Radiance ID decides alone, its encrypted cache answers when it can't (core/RadianceIdRetired, core/RadianceIdCache) */
    public const RETIRED = 'retired';
    public const STEPS = [self::OFF, self::LOCAL, self::SHADOW, self::DECIDE, self::RETIRED];
    /** what Radiance ID may say in `step` */
    public const ANSWERED = [self::LOCAL, self::SHADOW, self::DECIDE, self::RETIRED];

    /** What judge()'s caller does at a sign-in: not Radiance ID's business, the P1 compare, ask Radiance ID, or the shop alone */
    public const PLAN_OFF = 'off';
    public const PLAN_SHADOW = 'shadow';
    public const PLAN_ASK = 'ask';
    public const PLAN_HOLD = 'hold';
    /** P3a: the shop is Retired (core/RadianceIdRetired decides, the cache answers when Radiance ID gives no signed decision) */
    public const PLAN_RETIRED = 'retired';

    /** The activity words after "password · " for a refusal for a ban (IAM Ban, core/RadianceIdBans): core/Auth reads them to say the plain refusal */
    public const HOW_BANNED = 'banned in Radiance ID';

    public const TABLE = 'rpos_iam_decide';
    public const MISMATCH = 'rpos_iam_mismatch';

    /** Failures in a row, and then how long Radiance ID is skipped (seconds) */
    public const FAIL_LIMIT = 3;
    public const SKIP_SECONDS = 60;
    /** How long a "shadow" from the owner's step is believed before the next sign-in asks again (seconds) */
    public const STEP_FRESH = 300;
    /** The heartbeat: an empty changes batch every this many seconds when nothing else went */
    public const HEARTBEAT = 300;
    /** The throttle: this many mismatches for one name within the window and Radiance ID is not asked about it */
    public const MISMATCH_LIMIT = 5;
    public const MISMATCH_WINDOW = 900;
    /** The fallback kinds counted (c_<kind>): the four Radiance ID takes, and local_no (reported as disagree) */
    public const KINDS = ['unreachable', 'behind', 'disagree', 'limited', 'local_no'];

    /** @var string|null the tests' switch (null: the shop's .env) */
    private static ?string $mode = null;
    /** @var \WeakMap<\PDO, bool>|null per connection: the shop file has the tables */
    private static ?\WeakMap $has = null;

    /** For the tests: the switch whatever the .env says (null: the .env again) */
    public static function use_mode(?string $mode): void
    {
        self::$mode = $mode;
    }

    /**
     * The shop's own switch, RADIANCE_ID: off (nothing, or any other word), shadow or decide (any case, trimmed). The demo
     * is always off. $env: a shop's settings read apart from the request (tools)
     */
    public static function mode(?array $env = null): string
    {
        if ($env === null) {
            if (Demo::on()) {
                return self::OFF;
            }
            if (self::$mode !== null) {
                return self::$mode;
            }
        }
        $env ??= $GLOBALS['rpos_env'] ?? [];
        if (Staging::on($env)) {
            return self::OFF; // RPOS_STAGING=1: Radiance ID is off, whatever the copied .env says
        }
        $value = strtolower(trim((string) ($env[RadianceIdOutbox::ENV] ?? '')));

        return in_array($value, [self::SHADOW, self::DECIDE, self::RETIRED], true) ? $value : self::OFF;
    }

    /** The lower of two steps (off < shadow < decide) */
    public static function lower(string $a, string $b): string
    {
        $order = array_flip(self::STEPS);

        return ($order[$a] ?? 0) <= ($order[$b] ?? 0) ? (in_array($a, self::STEPS, true) ? $a : self::OFF) : (in_array($b, self::STEPS, true) ? $b : self::OFF);
    }

    /**
     * The step a sign-in uses now: the lower of the shop's switch and the owner's step in Radiance ID's last signed
     * answer (taken as `decide` until an answer says otherwise, or when its `shadow` is older than STEP_FRESH, so the next
     * sign-in asks again and learns of a step forward). Off when Radiance ID isn't set up here
     */
    public static function effective(object $db, ?int $now = null): string
    {
        $mode = self::mode();
        // P3a (§API (P3) 1): a shop whose FILE is retired is Retired until the step back has run, whatever either switch says now
        // (its employees hold the marker, never a hash: only Radiance ID or its cache can check a password). Never the demo
        if ($mode !== self::OFF || RadianceIdCache::table($db)) {
            if (!Demo::on() && RadianceIdCache::is_retired($db)) {
                return self::RETIRED;
            }
        }
        if ($mode === self::RETIRED) {
            $mode = self::DECIDE; // both retired, the file not yet: Decides, as built, until tools/iam-retire.php has run
        }
        if ($mode !== self::DECIDE) {
            return $mode;
        }
        if (!RadianceIdOutbox::on($db) || !RadianceId::ready()) {
            return self::OFF;
        }
        $row = self::state($db->pdo(), self::prefix());
        $now ??= time();
        if ($row !== null && in_array($row['admin_step'], [self::LOCAL, self::SHADOW], true) && $now - (int) $row['admin_step_at'] < self::STEP_FRESH) {
            return (string) $row['admin_step'];
        }

        return self::DECIDE;
    }

    /**
     * What this sign-in does about Radiance ID: PLAN_ASK (ask it, judge()), PLAN_SHADOW (the shop decides, the compare is
     * queued as in P1), PLAN_HOLD (decide, but Radiance ID is skipped now: 3 failures in a row, or no state table yet; the
     * shop alone, nothing queued) or PLAN_OFF
     */
    public static function plan(object $db, ?int $now = null): string
    {
        $now ??= time();
        $step = self::effective($db, $now);
        if ($step === self::RETIRED) {
            return self::PLAN_RETIRED;
        }
        if ($step === self::LOCAL) {
            return self::PLAN_HOLD; // Radiance ID says local: the shop alone, nothing queued
        }
        if ($step === self::OFF || $step === self::SHADOW) {
            return $step === self::OFF ? self::PLAN_OFF : self::PLAN_SHADOW;
        }
        $pdo = $db->pdo();
        $prefix = self::prefix();
        if (!self::table($pdo, $prefix) || RadianceIdEpoch::read($pdo, $prefix) === null) {
            return self::PLAN_HOLD;
        }
        $row = self::state($pdo, $prefix);

        return $row === null || (int) $row['skip_until'] > $now ? self::PLAN_HOLD : self::PLAN_ASK;
    }

    /**
     * The sign-in at a shop that decides (core/Auth::attempt calls it only when plan() says ask): Radiance ID asked, the
     * table above applied, every side effect done. Never throws. The password is sealed at once and never kept
     * @param bool $local the shop's own answer for this password (always computed first)
     * @param int $person_id the shop's person for the name (0: none)
     * @param int|null $version the shop's hash version before any upgrade (null: no such person)
     * @return array{0: bool, 1: ?string} [the person is let in, the words after "password · " in the activity log; null: as today]
     */
    public static function judge(object $db, string $username, string $password, bool $local, int $person_id, ?int $version, string $device = 'web', ?int $now = null): array
    {
        $now ??= time();
        $listed = null;
        try {
            $pdo = $db->pdo();
            $prefix = self::prefix();
            // IAM Ban (#368, §API (Ban) 7): a person on the shop's list is refused whatever else is true, unless a signed `yes` lifts it
            $listed = RadianceIdBans::has($db, $person_id);
            $refused = [false, self::HOW_BANNED];
            // the throttle spares Radiance ID only the shop's no (what the mismatches are); a shop's yes is still asked, so a
            // person Radiance ID paused is never let in on the shop's password alone (Aikido: Improper Authentication)
            if (!$local && self::throttled($pdo, $prefix, $username, $now)) {
                return $listed ? $refused : [false, 'local fallback (throttled)'];
            }
            $got = self::ask($db, $username, $password, $version, $device, $now);
            if ($got === null) {
                return $listed ? $refused : [$local, null]; // nothing could be asked (a password too long to seal): as today
            }
            if ($got['kind'] === 'unreachable') {
                self::count($pdo, $prefix, 'unreachable');

                return $listed ? $refused : [$local, 'local fallback (unreachable)'];
            }
            if ($got['answer'] === 'banned') {
                // a decision, whatever `step` and `current` say: refused, the person on the list, a batch asked at once
                try {
                    RadianceIdBans::heard($db, $got['person'], $now);
                } catch (\Throwable $e) {
                    error_log('radiance-pos: the list of banned people could not be written (' . get_class($e) . ')'); // the refusal stands
                }
                if (!$local) {
                    // Radiance ID checked the right password and the shop says wrong: the two copies disagree (API (P2))
                    self::count($pdo, $prefix, 'local_no');
                    self::mismatch($pdo, $prefix, $username, $now);
                    self::out_of_step($pdo, $prefix, 'local_no', $now);
                    RadianceIdOutbox::resend($db, $person_id, $now);
                }

                return $refused;
            }
            if ($got['answer'] === 'yes' && $listed) {
                try {
                    RadianceIdBans::remove($db, $got['person'] > 0 ? $got['person'] : $person_id, $now);
                    $listed = RadianceIdBans::has($db, $person_id); // the ban was lifted: the table of P2 decides
                } catch (\Throwable $e) {
                    error_log('radiance-pos: the list of banned people could not be written (' . get_class($e) . ')');
                }
            }
            if ($listed) {
                return $refused;
            }
            if ($got['step'] !== self::DECIDE) {
                return [$local, null]; // the owner's step is shadow: the shop decides; Radiance ID has logged this check
            }
            $answer = $got['answer'];
            if ($answer === 'paused') {
                return [false, 'paused in Radiance ID'];
            }
            if ($answer === 'limited') {
                self::count($pdo, $prefix, 'limited');

                return [$local, 'local fallback (limited)'];
            }
            if (!$got['current']) {
                self::count($pdo, $prefix, 'behind');

                return [$local, 'local fallback (behind)'];
            }
            if ($answer === 'yes') {
                if ($local) {
                    return [true, 'Radiance ID'];
                }
                // the owner's rule: the shop's no decides. Counted, throttled, logged, the shop out of step, the hash again
                self::count($pdo, $prefix, 'local_no');
                self::mismatch($pdo, $prefix, $username, $now);
                self::out_of_step($pdo, $prefix, 'local_no', $now);
                $sent = RadianceIdOutbox::resend($db, $person_id, $now);
                self::log($db, $username, 'Radiance ID said yes, the shop said no: refused (local_no' . ($sent ? ', its record sent again' : '') . ')');

                return [false, 'refused (shop says no)'];
            }
            if ($local) {
                self::count($pdo, $prefix, 'disagree');
                self::out_of_step($pdo, $prefix, 'disagree', $now);
                RadianceIdOutbox::resend($db, $person_id, $now);

                return [true, 'local fallback (disagree)'];
            }

            return [false, null]; // no and no: refused, as today
        } catch (\Throwable $e) {
            // never shown, never a message (it could carry a value): the shop's own record decides
            error_log('radiance-pos: Radiance ID check failed (' . get_class($e) . ')');
            // Aikido: never a ban already read (nor one that can't be read now) lost to the fallback
            if ($listed === null) {
                try {
                    $listed = RadianceIdBans::has($db, $person_id);
                } catch (\Throwable) {
                    return [false, 'local fallback (unreachable)'];
                }
            }

            return $listed ? [false, self::HOW_BANNED] : [$local, 'local fallback (unreachable)'];
        }
    }

    /**
     * iam/check (§API (P2) 1) with the password sealed, the answer checked. Keeps the failures in a row (3: skip 60 s) and
     * learns the owner's step. null: nothing could be asked (no epoch, a password too long to seal)
     * @return array{kind: string, answer: string, current: bool, step: string, person: int}|null kind is "answer" or "unreachable"
     */
    private static function ask(object $db, string $username, string $password, ?int $version, string $device, int $now): ?array
    {
        $pdo = $db->pdo();
        $prefix = self::prefix();
        $slug = RadianceIdCompare::shop();
        $epoch = RadianceIdEpoch::read($pdo, $prefix);
        if ($slug === null || $slug === 'demo' || $epoch === null) {
            return null;
        }
        try {
            $sealed = RadianceId::seal($password); // at once: the plain one is not kept past this line
        } catch (\LengthException) {
            return null;
        }
        $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $body = json_encode([
            'v' => 1, 'shop' => $slug, 'username' => mb_substr(trim($username), 0, RadianceIdCompare::TEXT_MAX), 'password_sealed' => $sealed,
            'epoch' => $epoch, 'outbox_seq' => RadianceIdOutbox::last_seq($pdo, $prefix), 'hash_version' => $version,
            'address' => filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null,
            'device' => in_array($device, ['web', 'windows', 'android'], true) ? $device : 'unknown', 'at' => $now, 'knows' => RadianceId::KNOWS,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $sealed = '';
        $reply = RadianceId::post('check', $body, $now);
        $body = '';
        $data = $reply['answer'];
        $good = $reply['ok'] && in_array($data['answer'] ?? null, ['yes', 'no', 'paused', 'limited', 'banned'], true)
            && is_bool($data['current'] ?? null) && in_array($data['step'] ?? null, self::ANSWERED, true)
            && ($data['answer'] !== 'banned' || (is_int($data['person'] ?? null) && $data['person'] >= 1));
        if ($good && $data['step'] === self::RETIRED) {
            $data['step'] = self::DECIDE; // both retired but the file not yet: Radiance ID decides as at Decides
        }
        if (!$good) {
            self::failed($pdo, $prefix, $now);

            return ['kind' => 'unreachable', 'answer' => '', 'current' => false, 'step' => self::SHADOW, 'person' => 0];
        }
        self::succeeded($pdo, $prefix, (string) $data['step'], $now);

        return ['kind' => 'answer', 'answer' => (string) $data['answer'], 'current' => $data['current'], 'step' => (string) $data['step'],
            'person' => is_int($data['person'] ?? null) && $data['person'] >= 1 ? $data['person'] : 0];
    }

    // ---- the shop's memory of Radiance ID (rpos_iam_decide) ----------------------------------------------------------

    /** The shop file's table prefix */
    public static function prefix(): string
    {
        return defined('DB_PREFIX') ? (string) DB_PREFIX : '';
    }

    /** Whether the shop file has migration 0060's tables, read once per connection */
    public static function table(\PDO $pdo, string $prefix = ''): bool
    {
        self::$has ??= new \WeakMap();
        if (!isset(self::$has[$pdo])) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN (?, ?)");
            $stmt->execute([$prefix . self::TABLE, $prefix . self::MISMATCH]);
            self::$has[$pdo] = (int) $stmt->fetchColumn() === 2;
        }

        return self::$has[$pdo];
    }

    /**
     * The one row, made when it is not there yet; null when the shop file has no table
     * @return array<string, mixed>|null
     */
    public static function state(\PDO $pdo, string $prefix = ''): ?array
    {
        if (!self::table($pdo, $prefix)) {
            return null;
        }
        $table = '"' . $prefix . self::TABLE . '"';
        $pdo->exec('INSERT OR IGNORE INTO ' . $table . ' (id) VALUES (1)');
        $row = $pdo->query('SELECT * FROM ' . $table . ' WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, int|string|null> $set column => value (only our own column names) */
    private static function put(\PDO $pdo, string $prefix, array $set): void
    {
        if (self::state($pdo, $prefix) === null) {
            return;
        }
        $parts = [];
        foreach (array_keys($set) as $column) {
            $parts[] = '"' . $column . '" = :' . $column;
        }
        $pdo->prepare('UPDATE "' . $prefix . self::TABLE . '" SET ' . implode(', ', $parts) . ' WHERE id = 1')->execute($set);
    }

    /** A signed answer came: no failures in a row, and the owner's step in it */
    public static function succeeded(\PDO $pdo, string $prefix, string $step, int $now): void
    {
        self::learn($pdo, $prefix, $step, $now, true);
    }

    /** The owner's step from a signed answer (`shadow` or `decide`); $reset: also no failures in a row */
    public static function learn(\PDO $pdo, string $prefix, string $step, int $now, bool $reset = false): void
    {
        if (!in_array($step, self::ANSWERED, true)) {
            return;
        }
        // admin_step's CHECK (migration 0060) knows local, shadow and decide: a signed `retired` is kept as decide here (at or above
        // it) and as it is in rpos_iam_cache_state.signed_step (core/RadianceIdCache::learn_step)
        $step = $step === self::RETIRED ? self::DECIDE : $step;
        self::put($pdo, $prefix, ['admin_step' => $step, 'admin_step_at' => $now] + ($reset ? ['fails' => 0, 'skip_until' => 0] : []));
    }

    /** One failure more in a row; at FAIL_LIMIT Radiance ID is skipped for SKIP_SECONDS (and for as long as the failures go on) */
    public static function failed(\PDO $pdo, string $prefix, int $now): void
    {
        $row = self::state($pdo, $prefix);
        if ($row === null) {
            return;
        }
        $fails = (int) $row['fails'] + 1;
        self::put($pdo, $prefix, ['fails' => $fails, 'skip_until' => $fails >= self::FAIL_LIMIT ? $now + self::SKIP_SECONDS : (int) $row['skip_until']]);
    }

    /** One fallback of a kind counted (counts only) */
    public static function count(\PDO $pdo, string $prefix, string $kind): void
    {
        if (!in_array($kind, self::KINDS, true) || self::state($pdo, $prefix) === null) {
            return;
        }
        $pdo->exec('UPDATE "' . $prefix . self::TABLE . '" SET "c_' . $kind . '" = "c_' . $kind . '" + 1 WHERE id = 1');
    }

    /**
     * The fallbacks not yet reported, as the changes batch's `fallbacks` (§API (P2) 2); local_no (Radiance ID yes, the
     * shop no: the owner's rule, 2026-11-16) is reported beside them as its own count
     * @return array{unreachable: int, behind: int, disagree: int, limited: int, local_no: int}
     */
    public static function counts(\PDO $pdo, string $prefix = ''): array
    {
        $row = self::state($pdo, $prefix) ?? [];

        return [
            'unreachable' => (int) ($row['c_unreachable'] ?? 0),
            'behind' => (int) ($row['c_behind'] ?? 0),
            'disagree' => (int) ($row['c_disagree'] ?? 0),
            'limited' => (int) ($row['c_limited'] ?? 0),
            'local_no' => (int) ($row['c_local_no'] ?? 0),
        ];
    }

    /**
     * What Radiance ID acknowledged (counts() as sent) taken off, never below zero: what came after goes in the next batch
     * @param array{unreachable: int, behind: int, disagree: int, limited: int, local_no: int} $sent
     */
    public static function reported(\PDO $pdo, string $prefix, array $sent): void
    {
        $row = self::state($pdo, $prefix);
        if ($row === null) {
            return;
        }
        $pdo->prepare('UPDATE "' . $prefix . self::TABLE . '" SET c_unreachable = MAX(0, c_unreachable - :u), c_behind = MAX(0, c_behind - :b),
            c_disagree = MAX(0, c_disagree - :d), c_local_no = MAX(0, c_local_no - :n), c_limited = MAX(0, c_limited - :l) WHERE id = 1')
            ->execute(['u' => (int) $sent['unreachable'], 'b' => (int) $sent['behind'], 'd' => (int) $sent['disagree'], 'n' => (int) ($sent['local_no'] ?? 0), 'l' => (int) $sent['limited']]);
    }

    /** The shop marked out of step with Radiance ID: when and why (kept until a batch with its resent hash is acknowledged) */
    public static function out_of_step(\PDO $pdo, string $prefix, string $why, int $now): void
    {
        self::put($pdo, $prefix, ['out_of_step_at' => $now, 'out_of_step_why' => $why]);
    }

    /** The shop is in step again (its changes all went): the mark removed. Returns whether there was one */
    public static function in_step(\PDO $pdo, string $prefix): bool
    {
        $row = self::state($pdo, $prefix);
        if ($row === null || $row['out_of_step_at'] === null) {
            return false;
        }
        self::put($pdo, $prefix, ['out_of_step_at' => null, 'out_of_step_why' => null]);

        return true;
    }

    /** Whether a heartbeat is due: nothing reached Radiance ID in HEARTBEAT seconds (false when the shop file has no table) */
    public static function heartbeat_due(\PDO $pdo, string $prefix, int $now): bool
    {
        $row = self::state($pdo, $prefix);

        return $row !== null && $now - (int) $row['heartbeat_at'] >= self::HEARTBEAT;
    }

    public static function heartbeat_done(\PDO $pdo, string $prefix, int $now): void
    {
        self::put($pdo, $prefix, ['heartbeat_at' => $now]);
    }

    /** A changes batch is due at once (IAM Ban: after a signed `banned` answer, so the shop's list is asked for within seconds) */
    public static function heartbeat_now(\PDO $pdo, string $prefix): void
    {
        self::put($pdo, $prefix, ['heartbeat_at' => 0]);
    }

    // ---- the throttle -------------------------------------------------------------------------------------------------

    private static function key(string $username): string
    {
        return mb_substr(mb_strtolower(trim($username)), 0, RadianceIdCompare::TEXT_MAX);
    }

    /** One mismatch for this name (and the old ones trimmed) */
    public static function mismatch(\PDO $pdo, string $prefix, string $username, int $now): void
    {
        if (!self::table($pdo, $prefix) || self::key($username) === '') {
            return;
        }
        $table = '"' . $prefix . self::MISMATCH . '"';
        $pdo->prepare('DELETE FROM ' . $table . ' WHERE at < :old')->execute(['old' => $now - 4 * self::MISMATCH_WINDOW]);
        $pdo->prepare('INSERT INTO ' . $table . ' (at, name_key) VALUES (:at, :k)')->execute(['at' => $now, 'k' => self::key($username)]);
    }

    /** Whether this name has had MISMATCH_LIMIT mismatches in the last MISMATCH_WINDOW seconds: Radiance ID is not asked about it */
    public static function throttled(\PDO $pdo, string $prefix, string $username, int $now): bool
    {
        if (!self::table($pdo, $prefix) || self::key($username) === '') {
            return false;
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM "' . $prefix . self::MISMATCH . '" WHERE name_key = :k AND at > :since');
        $stmt->execute(['k' => self::key($username), 'since' => $now - self::MISMATCH_WINDOW]);

        return (int) $stmt->fetchColumn() >= self::MISMATCH_LIMIT;
    }

    /** One line in the activity log: a name and a few words, never a password or a hash */
    private static function log(object $db, string $username, string $words): void
    {
        try {
            Activity::log($db, 'iam.mismatch', 'employees', '', mb_substr(trim($username), 0, 64) . ' · ' . $words, null, null, 0);
        } catch (\Throwable) {
            // the log never breaks a sign-in
        }
    }
}
