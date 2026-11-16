<?php
namespace Radiance;

/**
 * The shop's list of banned people, IAM Ban (radiance-pos #368; migrations/0071; radianceph docs/IAM.md §API (Ban) 5, 6, 7, 8;
 * radianceph PR #150; owner, 2026-11-16: "Bagong Ban, permanente", "Isang account lang", "Ipakita sa Employees"). The owner bans one
 * Radiance ID account in IAM; Radiance ID refuses it at every door and says so to POS v3, which keeps person ids here (`rpos_iam_banned`,
 * never a name, an email or a reason, never synced to devices) so it refuses the person even while Radiance ID can't be reached.
 *
 * - When the list counts (counts()): while the shop's own RADIANCE_ID is shadow, decide or retired, or its file is retired; never the
 *   demo. With the switch off the list is kept and never read.
 * - How it changes, each in one local transaction with no network call inside:
 *     a changes answer's `banned` list (Shadow, Decides)   replace(): becomes exactly it
 *     a signed `banned` check answer (Decides, Retired)    add(.., 'check'), and a batch asked at once (heartbeat_now + send_soon)
 *     a signed `yes` (Decides, Retired)                    remove(): Radiance ID never says yes to a banned account, so it was lifted
 *     an applied cache entry (Retired)                     from_cache(): `banned` true adds, false removes
 *   Every person added: their device tokens ended (as a password set does) and the activity line `iam.banned` (`maria · Radiance ID`);
 *   removed: `iam.unbanned`. Nothing else of the employee changes (BIR: the row, grants, sales and activity stay).
 * - A banned person is refused at every door once their proof has checked (core/Auth, core/Passkeys, modules/login, modules/sync); an
 *   open web session ends at the next request (modules/guard, end_session()); the apps' pull names them (modules/sync, ids()).
 * Never a reason, a name, a hash or a password here. Tests: tests/RadianceIdBansTest.php.
 */
final class RadianceIdBans
{
    public const TABLE = 'rpos_iam_banned';
    /** How a person came on the list: Radiance ID's list, a signed check answer, or the cache */
    public const HOWS = ['list', 'check', 'cache'];
    /** The most ids a changes answer's list may carry (§API (Ban) 5) */
    public const MAX_LIST = 2000;

    /** @var \WeakMap<object, bool>|null per connection: the shop file has migration 0071's table */
    private static ?\WeakMap $has = null;

    /** Whether the shop file has migration 0071's table (read once per connection) */
    public static function table(object $db): bool
    {
        if (!method_exists($db, 'pdo')) {
            return false; // a test's small stand-in for the shop's Db
        }
        self::$has ??= new \WeakMap();
        $pdo = $db->pdo();
        if (!isset(self::$has[$pdo])) {
            $prefix = defined('DB_PREFIX') ? (string) DB_PREFIX : '';
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$prefix . self::TABLE]);
            self::$has[$pdo] = (int) $stmt->fetchColumn() === 1;
        }

        return self::$has[$pdo];
    }

    /** For the tests: the table looked for again */
    public static function forget(): void
    {
        self::$has = null;
    }

    /** Whether the shop's list is read now: the shop's switch is shadow, decide or retired (or its file is retired), and it is not the demo */
    public static function counts(object $db): bool
    {
        if (Demo::on()) {
            return false;
        }

        return RadianceIdDecide::mode() !== RadianceIdDecide::OFF || RadianceIdCache::is_retired($db);
    }

    /** Whether this person is on the shop's list, and the list counts (one primary-key read) */
    public static function has(object $db, int $person_id): bool
    {
        if ($person_id <= 0 || !self::table($db) || !self::counts($db)) {
            return false;
        }

        return $db->value('SELECT 1 FROM {' . self::TABLE . '} WHERE person_id = :p', ['p' => $person_id]) !== null;
    }

    /**
     * Which of these people are on the list (read once for a page of people, never per row); [] while the list doesn't count
     * @param list<int> $person_ids
     * @return array<int, true> person id => true
     */
    public static function among(object $db, array $person_ids): array
    {
        $person_ids = array_values(array_unique(array_filter(array_map('intval', $person_ids), static fn (int $id): bool => $id > 0)));
        if ($person_ids === [] || !self::table($db) || !self::counts($db)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($person_ids, 500) as $chunk) {
            $marks = [];
            $params = [];
            foreach ($chunk as $i => $id) {
                $marks[] = ':p' . $i;
                $params['p' . $i] = $id;
            }
            foreach ($db->select('SELECT person_id FROM {' . self::TABLE . '} WHERE person_id IN (' . implode(', ', $marks) . ')', $params) as $row) {
                $out[(int) $row['person_id']] = true;
            }
        }

        return $out;
    }

    /** Whether anyone is on the list and it counts (one read): Office > Employees draws its column only then */
    public static function any(object $db): bool
    {
        return self::table($db) && self::counts($db) && $db->value('SELECT 1 FROM {' . self::TABLE . '} LIMIT 1') !== null;
    }

    /**
     * The shop's list for sync/pull's answer (§API (Ban) 8): person ids ascending while the list counts, [] otherwise
     * @return list<int>
     */
    public static function ids(object $db): array
    {
        if (!self::table($db) || !self::counts($db)) {
            return [];
        }

        return array_map('intval', array_column($db->select('SELECT person_id FROM {' . self::TABLE . '} ORDER BY person_id'), 'person_id'));
    }

    /**
     * A changes answer's `banned` list read: the person ids when it is a well-formed list (ascending, each once, positive integers, at
     * most MAX_LIST), null when it is absent or malformed. Absent is never empty: null means "leave the shop's list as it is"
     * @return list<int>|null
     */
    public static function list_of(mixed $banned): ?array
    {
        if (!is_array($banned) || !array_is_list($banned) || count($banned) > self::MAX_LIST) {
            return null;
        }
        $last = 0;
        foreach ($banned as $id) {
            if (!is_int($id) || $id <= $last) {
                return null;
            }
            $last = $id;
        }

        return $banned;
    }

    /**
     * The list becomes exactly $ids (a present `banned` of a changes answer): the new ones added (`list`), the ones not in it removed
     * $sent_at: when the batch that brought this list was SENT (Unix seconds). A person a signed `banned` answer (`check`) put on the list at or
     * after that moment is newer than the list (computed before it) and stays, so a fresh check's ban is never wiped by a list that was already
     * on its way; the next list carries them. null: no such protection (the caller has no send time)
     * @param list<int> $ids
     */
    public static function replace(object $db, array $ids, ?int $now = null, ?int $sent_at = null): void
    {
        if (!self::table($db)) {
            return;
        }
        $now ??= time();
        $db->transaction(static function (object $db) use ($ids, $now, $sent_at): void {
            $have = [];
            foreach ($db->select('SELECT person_id, since, how FROM {' . self::TABLE . '}') as $row) {
                $have[(int) $row['person_id']] = $sent_at !== null && $row['how'] === 'check' && (int) $row['since'] >= $sent_at;
            }
            foreach (array_diff($ids, array_keys($have)) as $id) {
                self::put($db, (int) $id, 'list', $now);
            }
            foreach ($have as $id => $newer) {
                if (!$newer && !in_array($id, $ids, true)) {
                    self::take($db, $id, $now);
                }
            }
        });
    }

    /** One person added (a signed `banned` answer: how `check`); true when they were not on the list yet */
    public static function add(object $db, int $person_id, string $how = 'check', ?int $now = null): bool
    {
        if ($person_id <= 0 || !self::table($db)) {
            return false;
        }
        $now ??= time();

        return (bool) $db->transaction(static fn (object $db): bool => self::put($db, $person_id, $how, $now));
    }

    /** One person taken off (a signed `yes`: the ban was lifted); true when they were on the list */
    public static function remove(object $db, int $person_id, ?int $now = null): bool
    {
        if ($person_id <= 0 || !self::table($db)) {
            return false;
        }
        $now ??= time();

        return (bool) $db->transaction(static fn (object $db): bool => self::take($db, $person_id, $now));
    }

    /**
     * An applied cache entry (core/RadianceIdCache::apply_page, inside the page's transaction): `banned` puts the person on the list
     * (`cache`) or takes them off
     */
    public static function from_cache(object $db, int $person_id, bool $banned, ?int $now = null): void
    {
        $banned ? self::add($db, $person_id, 'cache', $now) : self::remove($db, $person_id, $now);
    }

    /**
     * A signed `banned` answer was heard: the person on the list, and (when they are new there) a changes batch asked for at once, so
     * the list made after the ban follows within seconds (§API (Ban) 7)
     */
    public static function heard(object $db, int $person_id, ?int $now = null): void
    {
        if (self::add($db, $person_id, 'check', $now)) {
            try {
                RadianceIdDecide::heartbeat_now($db->pdo(), RadianceIdDecide::prefix());
                RadianceIdOutbox::send_soon($db);
            } catch (\Throwable) {
                // asking for the batch never changes the refusal
            }
        }
    }

    /**
     * The open web session of a banned person ended (modules/guard, on every request with a signed-in employee): not Radiance support, not
     * Radiance support viewing as someone, not an access key's session. $session is emptied (a new CSRF token) and the sign-in page
     * shows the plain refusal once; the activity line `iam.session_ended`. The caller then regenerates the session id
     * @param array<string, mixed> $session
     * @return bool whether it ended
     */
    public static function end_session(object $db, array &$session): bool
    {
        $person = (int) ($session['rpos_person_id'] ?? 0);
        if ($person <= 0 || isset($session[Support::SESSION]) || isset($session[AccessKey::SESSION]) || Support::viewing($session) > 0 || !self::has($db, $person)) {
            return false;
        }
        $username = (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person]) ?? '');
        Activity::log($db, 'iam.session_ended', 'employees', (string) $person, $username . ' · banned in Radiance ID', null, null, $person);
        Lang::load('rpos_iam');
        $session = ['rpos_csrf' => bin2hex(random_bytes(32)), 'rpos_login_error' => Lang::line(Auth::BANNED)];

        return true;
    }

    /** The person put on the list (inside a transaction): true when they were not there yet; their device tokens end, one activity line */
    private static function put(object $db, int $person_id, string $how, int $now): bool
    {
        if (!in_array($how, self::HOWS, true)) {
            $how = 'check';
        }
        $added = $db->exec('INSERT OR IGNORE INTO {' . self::TABLE . '} (person_id, since, how) VALUES (:p, :s, :h)', ['p' => $person_id, 's' => $now, 'h' => $how]) > 0;
        if ($added) {
            Passkeys::end_device_tokens($db, $person_id, $now);
            Activity::log($db, 'iam.banned', 'employees', (string) $person_id, self::name($db, $person_id) . ' · Radiance ID', null, null, 0);
        }

        return $added;
    }

    /** The person taken off the list (inside a transaction): true when they were on it */
    private static function take(object $db, int $person_id, int $now): bool
    {
        $gone = $db->exec('DELETE FROM {' . self::TABLE . '} WHERE person_id = :p', ['p' => $person_id]) > 0;
        if ($gone) {
            Activity::log($db, 'iam.unbanned', 'employees', (string) $person_id, self::name($db, $person_id) . ' · Radiance ID', null, null, 0);
        }

        return $gone;
    }

    /** A person's username for the activity line ("#5" when the shop has no such employee) */
    private static function name(object $db, int $person_id): string
    {
        $name = (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) ?? '');

        return $name !== '' ? mb_substr($name, 0, 64) : '#' . $person_id;
    }
}
