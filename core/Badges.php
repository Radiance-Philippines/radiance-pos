<?php
namespace Radiance;

/**
 * The top bar's two counts (#31, #32), drawn with every page and sent with every live event (Events::emit_with_badges):
 * - notice: the person's notices newer than the newest one they have seen on the Notice board (rpos_notice_seen).
 *   The first time it is asked, everything so far counts as seen, so the badge starts at 0 and counts only new ones;
 * - chat: the messages of the person's conversations (direct, and the branch channels of the stock locations they
 *   hold a sales or items permission on) that others wrote after the last one they read, within CHAT_DAYS.
 * Both are 0 on a shop file without the tables (during a release). Unit-tested: tests/LiveMessagingTest.php.
 */
final class Badges
{
    public const CHAT_DAYS = 30;

    /**
     * Both counts; 0 for a feature the admin has off for the shop (#326, core/Features: Notices, Chat), nothing read
     * @return array{notice: int, chat: int}
     */
    public static function counts(object $db, int $person_id): array
    {
        return ['notice' => Features::on('notices') ? self::notices($db, $person_id) : 0, 'chat' => Features::on('chat') ? self::chat($db, $person_id) : 0];
    }

    public static function notices(object $db, int $person_id): int
    {
        if ($person_id <= 0) {
            return 0;
        }
        try {
            $seen = $db->value('SELECT notice_id FROM {rpos_notice_seen} WHERE person_id = :person', ['person' => $person_id]);
            if ($seen === null) {
                self::seen_notices($db, $person_id);

                return 0;
            }

            return (int) $db->value('SELECT COUNT(*) FROM {notice_persons} WHERE person_id = :person AND notice_id > :seen', ['person' => $person_id, 'seen' => (int) $seen]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** The board was opened: the person's newest notice is seen now (their Notice badge is 0) */
    public static function seen_notices(object $db, int $person_id): void
    {
        try {
            $newest = (int) $db->value('SELECT MAX(notice_id) FROM {notice_persons} WHERE person_id = :person', ['person' => $person_id]);
            $db->exec('INSERT INTO {rpos_notice_seen} (person_id, notice_id) VALUES (:person, :id)'
                . ' ON CONFLICT (person_id) DO UPDATE SET notice_id = MAX(notice_id, excluded.notice_id)', ['person' => $person_id, 'id' => $newest]);
        } catch (\Throwable $e) {
            error_log('radiance-pos badges: notices seen not saved: ' . $e->getMessage());
        }
    }

    public static function chat(object $db, int $person_id): int
    {
        if ($person_id <= 0) {
            return 0;
        }
        try {
            // conversation by conversation, only the messages after the person's last read one (CROSS JOIN keeps that
            // order: rpos_chat_messages__thread is read from the read mark on), never every message kept: with the
            // retention's 30,000 messages 2.4 ms a page, 0.1 ms now. The rows are the same: every message has its
            // thread (the foreign key), so starting from the threads finds the same messages and the same read marks.
            return (int) $db->value(
                'SELECT COUNT(*) FROM {rpos_chat_threads} t'
                . ' LEFT JOIN {rpos_chat_reads} r ON r.thread_id = t.thread_id AND r.person_id = :me'
                . ' CROSS JOIN {rpos_chat_messages} m ON m.thread_id = t.thread_id AND m.message_id > COALESCE(r.message_id, 0)'
                . ' WHERE m.person_id <> :me AND m.created_at >= :since'
                . " AND ((t.kind = 'direct' AND (t.person_low = :me OR t.person_high = :me))"
                . " OR (t.kind = 'location' AND t.location_id IN (" . self::LOCATIONS_SQL . ')))',
                ['me' => $person_id, 'since' => date('Y-m-d H:i:s', time() - self::CHAT_DAYS * 86400)]
            );
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The stock locations (not deleted) where :me holds a sales or items permission: their branch channels are theirs
     * (Employee::get_employees_with_access_to_location, C-036, the same people a location's notice goes to)
     */
    public const LOCATIONS_SQL = 'SELECT perm.location_id FROM {grants} g JOIN {permissions} perm ON perm.permission_id = g.permission_id'
        . " JOIN {stock_locations} sl ON sl.location_id = perm.location_id WHERE g.person_id = :me AND perm.module_id IN ('sales', 'items') AND sl.deleted = 0";
}
