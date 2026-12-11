<?php
namespace Radiance;

/**
 * Signing in at a Retired shop, IAM P3a (radiance-pos #366; radianceph docs/IAM.md §4.4, §API (P3) 1, 6, 7; PR #138): Radiance
 * ID decides alone, and the shop's encrypted cache (core/RadianceIdCache) answers ONLY when Radiance ID gives no signed
 * decision. The shop's employees hold the marker `!radiance-id`, never a hash, so nothing here can fall back to a local hash.
 *
 *   Radiance ID's signed answer               The person                                              Activity words after "password · "
 *   yes                                       in, as the answer's `person`, when the shop's rules      Radiance ID
 *                                             let that employee in (the row is there, not deleted,
 *                                             not support, not an access key's); else refused
 *   no                                        refused, as today; NEVER the cache on a no               (none)
 *   paused                                    refused, a wrong password's words                        paused in Radiance ID
 *   limited                                   refused, "Too many tries. Try again in {n} minutes."    limited in Radiance ID
 *   no answer in 3 s, refused connection, any HTTP error, a signed ok:false, unsigned or badly signed:   THE CACHE answers (§7)
 *     3 such in a row: Radiance ID is skipped for 60 s (core/RadianceIdDecide's counter, shared with the P2 check) and the cache
 *     answers at once meanwhile.
 *   The cache (§7): usable (key file, its id is the state's key_id, rows) or CACHE MISSING; the live rows of that username
 *   (none: refused, with the time of a wrong password; two or more: cache missing); the box must open (else cache missing);
 *   paused: refused (paused (cache)); the password checked by kind; right: in as the row's person under the shop's rules; counted
 *   `cache`, and `cache_stale` + "(not checked 7 days)" when the last passed check is over 7 days old (nobody is locked out).
 *   CACHE MISSING nobody can be checked, so nobody is let in and nobody is told their password is wrong: "Signing in isn't
 *   possible right now. Try again in a few minutes." (the apps: 409 signin_later); counted cache_missing.
 * The password asked again (purpose `confirm`) goes the same way; a `yes` counts only for the session's own person (confirm()).
 * An unknown name takes as long as a wrong password both ways (a dummy bcrypt). Never a password, hash or sealed value in a
 * log, a count or an exception. Tests: tests/RadianceIdRetiredTest.php.
 */
final class RadianceIdRetired
{
    public const IN = 'in';
    public const REFUSED = 'refused';
    /** nobody could be checked (cache missing): "try again in a few minutes" */
    public const LATER = 'later';
    public const LIMITED = 'limited';
    /** IAM Ban (#368): Radiance ID said `banned` (the password was right), or the cache's row or the shop's list did: the plain refusal */
    public const BANNED = 'banned';
    /** The longest wait said for `limited` (minutes) */
    public const MAX_WAIT_MINUTES = 15;

    /**
     * A password sign-in at a Retired shop (core/Auth::attempt calls it when the shop's effective step is retired)
     * @param string $purpose signin or confirm
     * @return array{0: string, 1: int, 2: ?string, 3: int} [IN|REFUSED|LATER|LIMITED, the person (IN only), the activity words, the minutes to wait (LIMITED only)]
     */
    public static function sign_in(object $db, string $username, string $password, string $device = 'web', string $purpose = 'signin', ?int $now = null): array
    {
        $now ??= time();
        // 1. ONLY the network call and the check of its answer decide. Anything local that goes wrong is no reason to ask the cache
        //    after a signed no, paused or limited: that refuses (never a fall to the cache)
        $call = ['decision' => null, 'fail' => false, 'refuse' => false, 'data' => []];
        try {
            $call = self::call($db, $username, $password, $device, $purpose, $now);
        } catch (\Throwable $e) {
            error_log('radiance-pos: Radiance ID check at a retired shop failed (' . get_class($e) . ')'); // never a message: it could carry a value
        }
        if ($call['refuse']) {
            password_verify($password, Auth::timing_hash()); // a password too long to seal: a wrong one's time
            return [self::REFUSED, 0, null, 0];
        }
        $got = $call['decision'];
        // 2. the bookkeeping, apart: it can never change the decision
        try {
            self::bookkeeping($db, $call, $now);
        } catch (\Throwable $e) {
            error_log('radiance-pos: Radiance ID bookkeeping at a retired shop failed (' . get_class($e) . ')');
        }
        if ($got !== null) {
            switch ($got['answer']) {
                case 'banned':
                    // a decision, never the cache: the person on the shop's list, a pull asked at once, the plain refusal (the password was right)
                    try {
                        RadianceIdBans::heard($db, (int) $got['person'], $now);
                    } catch (\Throwable $e) {
                        error_log('radiance-pos: the list of banned people could not be written (' . get_class($e) . ')'); // the refusal stands
                    }

                    return [self::BANNED, 0, RadianceIdDecide::HOW_BANNED, 0];
                case 'yes':
                    try {
                        RadianceIdBans::remove($db, (int) $got['person'], $now); // Radiance ID never says yes to a banned account: the ban was lifted
                    } catch (\Throwable $e) {
                        error_log('radiance-pos: the list of banned people could not be written (' . get_class($e) . ')');
                    }

                    return self::may($db, (int) $got['person']) ? [self::IN, (int) $got['person'], 'Radiance ID', 0] : [self::REFUSED, 0, null, 0];
                case 'paused':
                    return [self::REFUSED, 0, 'paused in Radiance ID', 0];
                case 'limited':
                    $minutes = max(1, min(self::MAX_WAIT_MINUTES, (int) ceil(((int) ($got['retry_after'] ?? 60)) / 60)));

                    return [self::LIMITED, 0, 'limited in Radiance ID', $minutes];
                default:
                    return [self::REFUSED, 0, null, 0]; // no: never the cache on a no
            }
        }

        return self::from_cache($db, $username, $password, $now);
    }

    /**
     * The password asked again (§API (P3) 5, purpose `confirm`): whether $password is the person's own. Radiance ID's `yes`
     * counts only when its `person` is this person; a `no`, `paused` or `limited` is false; with no decision the cache answers
     */
    public static function confirm(object $db, int $person_id, string $password): bool
    {
        $username = (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $person_id]) ?? '');
        if ($username === '' || $password === '') {
            return false;
        }
        [$result, $person] = self::sign_in($db, $username, $password, 'web', 'confirm');
        Activity::log($db, $result === self::IN && $person === $person_id ? 'auth.confirmed' : 'auth.confirm_failed', 'employees', (string) $person_id, $username . ' · password asked again', null, null, $person_id);

        return $result === self::IN && $person === $person_id;
    }

    /** Whether the shop's own rules let this employee in: the row is there, not deleted, not Radiance support, not an access key's */
    public static function may(object $db, int $person_id): bool
    {
        $row = $person_id > 0 ? $db->row('SELECT person_id, username FROM {employees} WHERE person_id = :p AND deleted = 0', ['p' => $person_id]) : null;

        return $row !== null && !Support::is_name((string) $row['username']) && !AccessKey::is_name((string) $row['username']);
    }

    /**
     * iam/check at a retired shop (§API (P3) 6): the network call and the check of its answer, nothing else. Returns
     *   decision  Radiance ID's signed decision {answer, person, cache_seq, retry_after}, or null: no decision, the cache answers
     *   fail      true when there was NO ANSWER (timeout, refused, 5xx, unsigned, badly signed): only these count toward the 3-in-a-row skip
     *   refuse    true for a password too long to seal: refused outright, never sent to the cache (amendment D)
     *   data      the trusted answer's JSON, for the bookkeeping
     * A signed 429 `rate_limited` IS a decision (amendment A): refused like `limited`, `retry_after` from its body or Retry-After. A
     * signed 4xx other than that (`expired` from clock skew, say) gives no decision but is not "no answer" (amendment C)
     * @return array{decision: ?array{answer: string, person: int, cache_seq: ?int, retry_after: ?int}, fail: bool, refuse: bool, data: array<string, mixed>, skipped?: bool}
     */
    private static function call(object $db, string $username, string $password, string $device, string $purpose, int $now): array
    {
        $none = ['decision' => null, 'fail' => false, 'refuse' => false, 'data' => []];
        // amendment D, BEFORE every early return (skipped, no epoch, no keys): a password too long to seal is refused outright, a wrong
        // one's words and time, and never reaches the cache or its hash check
        if (strlen($password) > RadianceId::MAX_PLAIN) {
            return ['refuse' => true] + $none;
        }
        $pdo = $db->pdo();
        $prefix = RadianceIdDecide::prefix();
        $state = RadianceIdDecide::state($pdo, $prefix);
        if ($state !== null && (int) $state['skip_until'] > $now) {
            return $none; // 3 failures in a row: skipped for 60 s, the cache answers at once
        }
        $slug = RadianceIdCompare::shop();
        $epoch = RadianceIdEpoch::read($pdo, $prefix);
        if ($slug === null || $slug === 'demo' || $epoch === null || !RadianceId::ready()) {
            return $none;
        }
        try {
            $sealed = RadianceId::seal($password); // at once: the plain one is not kept past this line
        } catch (\LengthException) {
            return ['refuse' => true] + $none; // too long to seal: a wrong password's words and time, never the cache
        }
        $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $cache = RadianceIdCache::state($db);
        $body = json_encode([
            'v' => 1, 'shop' => $slug, 'username' => mb_substr(trim($username), 0, RadianceIdCompare::TEXT_MAX), 'password_sealed' => $sealed,
            'epoch' => $epoch, 'outbox_seq' => RadianceIdOutbox::last_seq($pdo, $prefix), 'hash_version' => null,
            'address' => filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null,
            'device' => in_array($device, ['web', 'windows', 'android'], true) ? $device : 'unknown', 'at' => $now,
            'purpose' => $purpose === 'confirm' ? 'confirm' : 'signin', 'cursor' => (int) ($cache['cursor'] ?? 0), 'knows' => RadianceId::KNOWS,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $sealed = '';
        $reply = RadianceId::post('check', $body, $now);
        $body = '';
        $data = $reply['answer'];
        $none['data'] = $data;
        $error = (string) ($reply['error'] ?? '');
        // amendment A: a signed 429 is a decision
        if ($error === 'rate_limited' && $reply['status'] === 429) {
            $after = is_int($data['retry_after'] ?? null) ? $data['retry_after'] : ($reply['retry_after'] ?? null);

            return ['decision' => ['answer' => 'limited', 'person' => 0, 'cache_seq' => null, 'retry_after' => is_int($after) ? $after : 900], 'data' => $data] + $none;
        }
        $good = $reply['ok'] && in_array($data['answer'] ?? null, ['yes', 'no', 'paused', 'limited', 'banned'], true)
            && in_array($data['step'] ?? null, RadianceIdDecide::ANSWERED, true)
            && (!in_array($data['answer'], ['yes', 'banned'], true) || (is_int($data['person'] ?? null) && $data['person'] >= 1));
        if (!$good) {
            // amendment C: only "no answer" counts toward the skip
            $none['fail'] = in_array($error, ['unreachable', 'untrusted'], true) || (int) $reply['status'] >= 500;

            return $none;
        }

        return ['decision' => ['answer' => (string) $data['answer'], 'person' => (int) ($data['person'] ?? 0),
            'cache_seq' => is_int($data['cache_seq'] ?? null) ? $data['cache_seq'] : null, 'retry_after' => is_int($data['retry_after'] ?? null) ? $data['retry_after'] : null],
            'data' => $data, 'fail' => false, 'refuse' => false];
    }

    /** What the call leaves behind (the step heard, the run of failures, a pull when behind): never changes the decision */
    private static function bookkeeping(object $db, array $call, int $now): void
    {
        $pdo = $db->pdo();
        $prefix = RadianceIdDecide::prefix();
        RadianceIdCache::learn_step($db, $call['data']['step'] ?? null, $now); // any trusted answer says the step
        if ($call['fail']) {
            RadianceIdDecide::failed($pdo, $prefix, $now);
        } elseif ($call['decision'] !== null && ($call['data']['step'] ?? null) !== null) {
            RadianceIdDecide::succeeded($pdo, $prefix, (string) $call['data']['step'], $now);
        }
        if ($call['decision'] !== null) {
            self::behind($db, $call['decision']['cache_seq']);
        }
    }

    /** The cache's turn (§7): Radiance ID gave no signed decision */
    private static function from_cache(object $db, string $username, string $password, int $now): array
    {
        try {
            $key = RadianceIdCache::usable_key($db);
            $slug = RadianceIdCompare::shop();
            if ($key === null || $slug === null) {
                return self::missing($db);
            }
            // amendment B: the shop-side limiter, whenever the cache answers (per username and per address)
            $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $wait = RadianceIdCache::limited_minutes($db, $username, $address, $now);
            if ($wait > 0) {
                return [self::LIMITED, 0, 'limited (cache)', $wait];
            }
            $rows = RadianceIdCache::by_username($db, trim($username));
            if ($rows === []) {
                password_verify($password, Auth::timing_hash()); // an unknown name takes as long as a wrong password
                RadianceIdCache::wrong_try($db, $username, $address, $now);

                return [self::REFUSED, 0, null, 0];
            }
            if (count($rows) > 1) {
                return self::missing($db); // it can't tell who
            }
            $row = $rows[0];
            $secrets = RadianceIdCache::open_box($key, $slug, $row, (string) $row['box']);
            if ($secrets === null) {
                return self::missing($db); // a damaged row is never used
            }
            // IAM Ban: a row with `banned` 1, or a person on the shop's list, is refused with the plain refusal after the right password; the
            // pause step doesn't apply to them (a banned account is never `paused` in the cache's words)
            $person = (int) $row['person_id'];
            $banned = (int) ($row['banned'] ?? 0) === 1 || RadianceIdBans::has($db, $person);
            if (!$banned && (int) $row['paused'] === 1) {
                return [self::REFUSED, 0, 'paused (cache)', 0];
            }
            $kind = $row['kind'] === null ? null : (string) $row['kind'];
            if (!RadianceIdCache::can_check($kind)) {
                return self::missing($db);
            }
            $right = RadianceIdCache::verify($kind, $secrets['hash'], $password);
            if ($kind === null) {
                password_verify($password, Auth::timing_hash()); // no password: the time of a check is spent
            }
            $secrets = ['hash' => null, 'totp' => null];
            if (!$right) {
                RadianceIdCache::wrong_try($db, $username, $address, $now);

                return [self::REFUSED, 0, null, 0];
            }
            if ($banned) {
                return [self::BANNED, 0, 'banned (cache)', 0];
            }
            // MFA on (IAM 4.9, 4.18 "MFA on, not yet checkable"): the shop can't check a second step, so the cache never
            // lets that account in on the password alone; Radiance ID decides for it, or it waits (Aikido: MFA bypass)
            if ((int) ($row['mfa'] ?? 0) === 1) {
                return [self::REFUSED, 0, 'mfa on (cache)', 0];
            }
            if (!self::may($db, $person)) {
                return [self::REFUSED, 0, null, 0];
            }
            RadianceIdCache::count($db, 'cache');
            if (RadianceIdCache::stale($db, $now)) {
                RadianceIdCache::count($db, 'cache_stale');

                return [self::IN, $person, 'cache (not checked 7 days)', 0];
            }

            return [self::IN, $person, 'cache', 0];
        } catch (\Throwable $e) {
            error_log('radiance-pos: the Radiance ID cache could not answer (' . get_class($e) . ')');

            return self::missing($db);
        }
    }

    /** Cache missing: nobody is let in and nobody is told their password is wrong */
    private static function missing(object $db): array
    {
        try {
            RadianceIdCache::count($db, 'cache_missing');
        } catch (\Throwable) {
            // counting never breaks the answer
        }

        return [self::LATER, 0, null, 0];
    }

    /** Radiance ID's answer shows the shop behind (its cache_seq above the cursor): a pull after the response, in the background */
    private static function behind(object $db, ?int $cache_seq): void
    {
        $state = RadianceIdCache::state($db);
        if ($cache_seq !== null && $state !== null && $cache_seq > (int) $state['cursor']) {
            RadianceIdOutbox::send_soon($db);
        }
    }
}
