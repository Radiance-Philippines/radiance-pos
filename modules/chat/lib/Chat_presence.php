<?php
use Radiance\AppConfig;
use Radiance\Lang;

require_once __DIR__ . '/Chat_store.php';

/**
 * Who is online in the staff chat (owner, 2026-10-25: "add online / active presence"; #105). A person is
 * - "Online" while a POS page of theirs is open in front of them: their browser's heartbeat (public/js/rpos-presence.js,
 *   POST chat/presence, every BEAT_SECONDS while the tab is visible, one for all their tabs) came in the last
 *   ONLINE_SECONDS;
 * - "Active 5 min ago" / "Active 3 hr ago" when it came earlier today (minutes for the first hour, also past midnight);
 * - "Last seen yesterday" / "Last seen 10/22/2026" before that;
 * - nothing at all when it never came.
 * Kept in rpos_presence (migration 0017), one row per person, written at most once every THROTTLE_SECONDS: the row is
 * read first (a WAL read never waits for a sale and takes no lock) and only a row a minute old is written, in one
 * statement. Never for Radiance's "super" (never shown as online to the shop's staff) nor a deleted employee.
 * Who may see whom is the chat's own rule (Chat_store::people: every other employee who is not deleted); "super" is
 * left out for everyone. Off with the shop's live updates (Settings > General, rpos_live = 0): no beat, no presence.
 * A missing table (a release on its way) is no presence, never an error. Unit-tested: tests/ChatPresenceTest.php.
 */
final class Chat_presence
{
    /** a heartbeat this recent is "Online" */
    public const ONLINE_SECONDS = 120;
    /** the row is written at most once in this many seconds */
    public const THROTTLE_SECONDS = 60;
    /** the browser's beat while a POS tab is visible: a little over the throttle, so each one is written */
    public const BEAT_SECONDS = 65;
    /** while the chat is open the browser asks who is online this often (and the dots follow) */
    public const POLL_SECONDS = 30;

    public const ON = 'on';
    public const AWAY = 'away';
    public const SEEN = 'seen';

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Presence is on for the shop: its live updates are (Settings > General, rpos_live; on unless set to 0) */
    public static function enabled(): bool
    {
        return AppConfig::get('rpos_live', '1') !== '0';
    }

    /**
     * The person has a POS page in front of them: their row moves to $now, unless it already moved in the last
     * THROTTLE_SECONDS (a row from the future, a clock put back, is written over). Never for "super" or a deleted
     * employee. Never throws: a heartbeat must never get in anyone's way.
     * @return bool whether the row was written
     */
    public function touch(int $person_id, string $now): bool
    {
        $at = strtotime($now);
        if ($person_id <= 0 || $at === false) {
            return false;
        }
        $cutoff = date('Y-m-d H:i:s', $at - self::THROTTLE_SECONDS);
        try {
            $last = $this->db->value('SELECT last_seen FROM {rpos_presence} WHERE person_id = :id', ['id' => $person_id]);
            if ($last !== null && (string) $last > $cutoff && (string) $last <= $now) {
                return false;
            }

            return $this->db->exec('INSERT INTO {rpos_presence} (person_id, last_seen) SELECT e.person_id, :now FROM {employees} e'
                . ' WHERE e.person_id = :id AND e.deleted = 0' . \Radiance\Support::not_sql($this->db, 'e.person_id')
                . ' ON CONFLICT (person_id) DO UPDATE SET last_seen = excluded.last_seen WHERE last_seen <= :cutoff OR last_seen > :now',
                ['id' => $person_id, 'now' => $now, 'cutoff' => $cutoff]) > 0;
        } catch (Throwable $e) {
            error_log('radiance-pos presence: not written: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Who $me may see online, as the chat shows them: each co-worker of Chat_store::people($me) with a heartbeat (not
     * "super", not deleted), and $me themself as online (they are looking at it) unless they are "super". Nothing for
     * someone who is not an employee (or no longer one).
     * @param array<int, string>|null $people Chat_store::people($me), when the caller has it already
     * @return array<int, array{state: string, text: string}>
     */
    public function visible(int $me, string $now, ?array $people = null): array
    {
        if ($me <= 0 || !self::enabled()) {
            return [];
        }
        $out = [];
        try {
            $mine = $this->db->value('SELECT username FROM {employees} WHERE person_id = :id AND deleted = 0', ['id' => $me]);
            if ($mine === null) {
                return [];
            }
            $people ??= (new Chat_store($this->db))->people($me);
            foreach ($this->db->select('SELECT r.person_id, r.last_seen, e.username FROM {rpos_presence} r JOIN {employees} e ON e.person_id = r.person_id WHERE e.deleted = 0') as $row) {
                $id = (int) $row['person_id'];
                if ($id === $me || \Radiance\Support::is($this->db, $id) || !array_key_exists($id, $people)) {
                    continue;
                }
                $state = self::state((string) $row['last_seen'], $now);
                if ($state !== null) {
                    $out[$id] = $state;
                }
            }
            if (!\Radiance\Support::is($this->db, $me)) {
                $out[$me] = ['state' => self::ON, 'text' => Lang::line('rpos_chat_online')];
            }
        } catch (Throwable $e) {
            return [];
        }

        return $out;
    }

    /**
     * A heartbeat's words at $now: Online, Active N min ago (2-59, also across midnight), Active N hr ago (today),
     * Last seen yesterday, Last seen <the shop's date>; null for none
     * @return array{state: string, text: string}|null
     */
    public static function state(?string $last_seen, string $now): ?array
    {
        $seen = $last_seen !== null && $last_seen !== '' ? strtotime($last_seen) : false;
        $at = strtotime($now);
        if ($seen === false || $at === false) {
            return null;
        }
        $ago = max(0, $at - $seen);
        if ($ago < self::ONLINE_SECONDS) {
            return ['state' => self::ON, 'text' => Lang::line('rpos_chat_online')];
        }
        if ($ago < 3600) {
            return ['state' => self::AWAY, 'text' => Lang::line('rpos_chat_active_min', (string) intdiv($ago, 60))];
        }
        $day = substr($last_seen, 0, 10);
        $today = substr($now, 0, 10);
        if ($day === $today) {
            return ['state' => self::AWAY, 'text' => Lang::line('rpos_chat_active_hr', (string) intdiv($ago, 3600))];
        }
        if ($day === date('Y-m-d', strtotime($today . ' -1 day'))) {
            return ['state' => self::SEEN, 'text' => Lang::line('rpos_chat_seen_yesterday')];
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return ['state' => self::SEEN, 'text' => Lang::line('rpos_chat_seen_date', $d ? $d->format(AppConfig::get('dateformat', 'm/d/Y') ?: 'm/d/Y') : $day)];
    }

    /**
     * How many of $members are online in $presence (a branch's "6 people · 3 online")
     * @param list<int> $members
     * @param array<int, array{state: string, text: string}> $presence
     */
    public static function online_count(array $members, array $presence): int
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $members)) as $id) {
            if (($presence[$id]['state'] ?? '') === self::ON) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * The map the browser follows (POST chat/presence with want=1): person id => [state, words]
     * @param array<int, array{state: string, text: string}> $presence
     * @return array<string, array{0: string, 1: string}>
     */
    public static function wire(array $presence): array
    {
        $out = [];
        foreach ($presence as $id => $p) {
            $out[(string) $id] = [$p['state'], $p['text']];
        }

        return $out;
    }
}
