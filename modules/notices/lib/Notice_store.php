<?php
require_once __DIR__ . '/Notice_links.php';

/**
 * The notices on the shop's file (save / delete / acknowledged, the people with access to a location, the allowed
 * locations): the board's pages, the
 * notice form's save with its recipients, the delete, the acknowledgement of a receiving notice. Every write is one
 * Db::transaction() (the write lock first, all or nothing). Unit-tested: tests/NoticesStoreTest.php.
 *
 * Fixed on purpose (data integrity), see Notices.php for the list.
 */
final class Notice_store
{
    /** The categories (constants.php NOTICE_CATEGORIES), in the form's order */
    public const CATEGORIES = ['EMPLOYEE', 'MEMO', 'SYSTEM', 'UPDATE', 'WARNING'];

    /**
     * No longer offered for a new notice (owner, 2026-10-25: "remove the user announcement we alkready have internal
     * chat.", #107): a notice to picked people is a chat message now. One already sent stays, readable and editable.
     */
    public const RETIRED = ['EMPLOYEE'];

    /** stock_location of a notice to every employee / to the employees picked by name */
    public const ALL = -1;
    public const TARGET_EMPLOYEES = -2;

    /** The notice board's page (Home::NOTICE_PAGE) */
    public const PAGE = 20;

    /**
     * The retention of UPDATE notices (the inventory, SRP and receiving notices; #107) when the shop has not set one,
     * as the chat's (#50). SYSTEM, MEMO, WARNING and EMPLOYEE notices are kept for good.
     */
    public const UPDATE_RETENTION_MONTHS = 6;
    public const UPDATE_RETENTION_SETTING = 'rpos_notice_update_months';

    /** The notices the nightly retention removes in one transaction (a cashier's sale never waits long) */
    public const EXPIRE_CHUNK = 200;

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    // ------------------------------------------------------------------ the notice board (one person's notices)

    /**
     * Notice::get_notices_by_person: a person's notices, newest first, one page; $search matches the title (LIKE, as
     * CodeIgniter's like(): %, _ and ! taken literally), $category one of CATEGORIES ('' = all)
     * @return list<array<string, mixed>>
     */
    public function board(int $person_id, string $search, string $category, int $offset, int $limit = self::PAGE): array
    {
        [$where, $params] = $this->board_filter($person_id, $search, $category);

        return $this->db->select(
            // with who made it (the notice's author: for an inventory, SRP or receiving notice, the employee who made the
            // change; owner, 2026-10-25: "can you pls include actor?", #68)
            // and the place it is about (#207, Notice_links: the button in its footer)
            'SELECT np.notice_id, n.title, n.message, n.category, n.created_at, n.acknowledgeable, n.isAcknowledged,'
            . ' n.author_id, a.first_name AS author_first, a.last_name AS author_last, n.target_route, n.target_id'
            . ' FROM {notice_persons} np JOIN {notices} n ON np.notice_id = n.notice_id LEFT JOIN {people} a ON a.person_id = n.author_id' . $where
            . ' ORDER BY n.created_at DESC, n.notice_id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
    }

    /** Notice::count_notices_by_person: how many board() would list without its page */
    public function board_count(int $person_id, string $search, string $category): int
    {
        [$where, $params] = $this->board_filter($person_id, $search, $category);

        return (int) $this->db->value('SELECT COUNT(*) FROM {notice_persons} np JOIN {notices} n ON np.notice_id = n.notice_id' . $where, $params);
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function board_filter(int $person_id, string $search, string $category): array
    {
        $where = ' WHERE np.person_id = :person';
        $params = ['person' => $person_id];
        if ($search !== '') {
            $where .= " AND n.title LIKE :search ESCAPE '!'";
            $params['search'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        }
        if ($category !== '') {
            $where .= ' AND n.category = :category';
            $params['category'] = $category;
        }

        return [$where, $params];
    }

    // ------------------------------------------------------------------ one notice

    /** Notice::get_info: the notice with its location's name, or null */
    public function notice(int $notice_id): ?array
    {
        return $this->db->row(
            'SELECT n.*, sl.location_name FROM {notices} n LEFT JOIN {stock_locations} sl ON sl.location_id = n.stock_location WHERE n.notice_id = :id',
            ['id' => $notice_id]
        );
    }

    /** @return list<int> Notice::get_persons */
    public function recipients(int $notice_id): array
    {
        return array_map('intval', array_column($this->db->select('SELECT person_id FROM {notice_persons} WHERE notice_id = :id ORDER BY person_id', ['id' => $notice_id]), 'person_id'));
    }

    /** The first and last name of a person (the form's Author), or null */
    public function person(int $person_id): ?array
    {
        return $this->db->row('SELECT person_id, first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $person_id]);
    }

    // ------------------------------------------------------------------ who a notice goes to

    /**
     * Stock_location::get_allowed_locations('items'): the locations the person holds an items permission for, not
     * deleted, as id => name (the form's Location list)
     * @return array<int, string>
     */
    public function allowed_locations(int $person_id): array
    {
        $rows = $this->db->select(
            "SELECT DISTINCT sl.location_id, sl.location_name FROM {stock_locations} sl"
            . ' JOIN {permissions} perm ON perm.location_id = sl.location_id'
            . ' JOIN {grants} g ON g.permission_id = perm.permission_id'
            . " WHERE g.person_id = :person AND perm.permission_id LIKE 'items%' AND sl.deleted = 0 ORDER BY sl.location_id",
            ['person' => $person_id]
        );
        $locations = [];
        foreach ($rows as $row) {
            $locations[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $locations;
    }

    /**
     * The form's employee list (employees/suggest there): every employee not deleted, by last name, as id => name; not
     * Radiance support (#124, core/Support)
     * @return array<int, string>
     */
    public function employees(): array
    {
        $names = [];
        foreach ($this->db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.deleted = 0' . \Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.last_name, p.first_name, e.person_id') as $row) {
            $names[(int) $row['person_id']] = trim($row['first_name'] . ' ' . $row['last_name']);
        }

        return $names;
    }

    /**
     * Who a saved notice goes to (Notices::save): EMPLOYEE the people picked; SYSTEM or "All" (-1) every employee not
     * deleted (Employee::get_all); a location the people holding a sales or items permission on it
     * (Employee::get_employees_with_access_to_location, C-036); never Radiance support (#124), who is not one of the
     * shop's people
     * @param list<int> $picked
     * @return list<int>
     */
    public function recipients_for(string $category, int $stock_location, array $picked): array
    {
        if ($category === 'EMPLOYEE') {
            return array_values(array_unique(array_map('intval', $picked)));
        }
        if ($category === 'SYSTEM' || $stock_location === self::ALL) {
            return array_keys($this->employees());
        }
        if ($stock_location <= 0) {
            return [];
        }

        return array_map('intval', array_column($this->db->select(
            // only people who are there (a grant can name a person gone from people, an orphan in old records, #56)
            'SELECT g.person_id FROM {grants} g JOIN {permissions} perm ON g.permission_id = perm.permission_id'
            . ' JOIN {stock_locations} sl ON perm.location_id = sl.location_id'
            . ' JOIN {people} pp ON pp.person_id = g.person_id'
            . " WHERE perm.module_id IN ('sales', 'items') AND sl.location_id = :loc" . \Radiance\Support::not_sql($this->db, 'g.person_id') . ' GROUP BY g.person_id ORDER BY g.person_id',
            ['loc' => $stock_location]
        ), 'person_id'));
    }

    // ------------------------------------------------------------------ writes

    /**
     * Notice::save + sync_persons_with_notice, in one transaction: a new notice (null) or the stored one updated
     * (category, title, message, location, author: the form's fields; an automatic notice keeps its acknowledgement
     * fields), then its recipients made exactly $recipients. An automatic notice may name its place (#207:
     * Notice_links::target, target_route and target_id); the form never does, so an edit keeps the stored one.
     * @param array{category: string, title: string, message: string, stock_location: int, target_route?: string, target_id?: ?int} $notice
     * @param list<int> $recipients
     * @return int the notice id
     */
    public function save(?int $notice_id, array $notice, array $recipients, int $author_id, string $now): int
    {
        return $this->db->transaction(function (object $db) use ($notice_id, $notice, $recipients, $author_id, $now): int {
            $row = [
                'category' => $notice['category'],
                'title' => $notice['title'],
                'message' => $notice['message'],
                'author_id' => $author_id,
                'stock_location' => $notice['stock_location'],
                // MySQL's ON UPDATE CURRENT_TIMESTAMP, in the shop's own time (SQLite's CURRENT_TIMESTAMP is UTC)
                'updated_at' => $now,
            ];
            if (isset($notice['target_route'])) {
                $row += Notice_links::target((string) $notice['target_route'], $notice['target_id'] ?? null);
            }
            if ($notice_id !== null && $this->notice($notice_id) !== null) {
                $db->update('notices', $row, 'notice_id = :id', ['id' => $notice_id]);
            } else {
                $notice_id = $db->insert('notices', $row + ['created_at' => $now]);
            }
            $had = $this->recipients($notice_id);
            $this->sync($notice_id, $recipients);
            // live (#31): the new recipients get it as a new notice (a toast, the badge), the others' boards refresh,
            // and the ones taken off it see it go
            $now_for = $this->recipients($notice_id);
            $title = \Radiance\Events::plain($notice['title']);
            \Radiance\Events::emit_with_badges($db, array_diff($now_for, $had), 'notice', ['notice_id' => $notice_id, 'title' => $title, 'new' => true], $now);
            \Radiance\Events::emit_with_badges($db, array_intersect($now_for, $had), 'notice', ['notice_id' => $notice_id, 'title' => $title, 'new' => false], $now);
            \Radiance\Events::emit_with_badges($db, array_diff($had, $now_for), 'notice', ['notice_id' => $notice_id, 'removed' => true], $now);
            // the phone alert (#175): the new recipients, not the author
            $author = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $author_id]);
            $from = trim((string) ($author['first_name'] ?? '') . ' ' . (string) ($author['last_name'] ?? ''));
            \Radiance\Push::add($db, array_diff($now_for, $had, [$author_id]), 'notice', static fn (string $l): array => [
                $from !== '' ? \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_notice_from', $from) : \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_notice_title'), $title,
            ], '', 'notice-' . $notice_id, $now);

            return $notice_id;
        });
    }

    /** sync_persons_with_notice: the ones no longer chosen removed, the new ones added (UNIQUE notice + person) */
    private function sync(int $notice_id, array $recipients): void
    {
        $have = $this->recipients($notice_id);
        $want = array_values(array_unique(array_map('intval', $recipients)));
        foreach (array_diff($have, $want) as $gone) {
            $this->db->exec('DELETE FROM {notice_persons} WHERE notice_id = :id AND person_id = :person', ['id' => $notice_id, 'person' => $gone]);
        }
        foreach (array_diff($want, $have) as $new) {
            $this->db->insert('notice_persons', ['notice_id' => $notice_id, 'person_id' => $new]);
        }
    }

    /** Notice::delete_list: the notices gone for good (their recipients with them, ON DELETE CASCADE); returns how many */
    public function delete(array $notice_ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $notice_ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($ids): int {
            $done = 0;
            $now = date('Y-m-d H:i:s');
            foreach ($ids as $id) {
                $had = $this->recipients($id);
                $db->exec('DELETE FROM {notice_persons} WHERE notice_id = :id', ['id' => $id]);
                $gone = $db->exec('DELETE FROM {notices} WHERE notice_id = :id', ['id' => $id]);
                $done += $gone;
                if ($gone > 0) {
                    \Radiance\Events::emit_with_badges($db, $had, 'notice', ['notice_id' => $id, 'removed' => true], $now);
                }
            }

            return $done;
        });
    }

    /**
     * Notices::acknowledged: a receiving notice (acknowledgement_type RECEIVING, acknowledgeable) addressed to this
     * person and not yet acknowledged gets isAcknowledged, acknowledged_by, acknowledged_at and "Acknowledged by:
     * First, Last" at the end of its message; the receiving its title links to (data-receiving-id: the notice's own,
     * never one from the request) gets the same line in its comment. One transaction.
     * @return string 'ok', or why not: 'not_possible' (no such notice, not a receiving notice, already acknowledged),
     *   'not_yours' (the notice is not addressed to this person)
     */
    public function acknowledge(int $notice_id, int $person_id, string $now): string
    {
        return $this->db->transaction(function (object $db) use ($notice_id, $person_id, $now): string {
            $notice = $this->notice($notice_id);
            if ($notice === null || (string) $notice['acknowledgement_type'] !== 'RECEIVING' || empty($notice['acknowledgeable']) || !empty($notice['isAcknowledged'])) {
                return 'not_possible';
            }
            if (!in_array($person_id, $this->recipients($notice_id), true)) {
                return 'not_yours';
            }
            $person = $this->person($person_id) ?? ['first_name' => '', 'last_name' => ''];
            $name = $person['first_name'] . ', ' . $person['last_name'];
            $receiving_id = self::receiving_id((string) $notice['title']);
            if ($receiving_id > 0) {
                $comment = $db->row('SELECT comment FROM {receivings} WHERE receiving_id = :id', ['id' => $receiving_id]);
                if ($comment !== null) {
                    $line = 'Acknowledged by: ' . $name;
                    $db->update('receivings', ['comment' => (string) $comment['comment'] !== '' ? $comment['comment'] . "\n" . $line : $line], 'receiving_id = :id', ['id' => $receiving_id]);
                }
            }
            $db->update('notices', [
                'isAcknowledged' => 1,
                'acknowledged_by' => $person_id,
                'acknowledged_at' => $now,
                'message' => $notice['message'] . "\n\n" . "<b>Acknowledged by:</b> <span class='badge'>" . $name . '</span>',
                'updated_at' => $now,
            ], 'notice_id = :id', ['id' => $notice_id]);
            \Radiance\Events::emit_with_badges($db, $this->recipients($notice_id), 'notice', ['notice_id' => $notice_id, 'acknowledged' => true, 'by' => trim($person['first_name'] . ' ' . $person['last_name'])], $now);

            return 'ok';
        });
    }

    // ------------------------------------------------------------------ the categories a notice may be given

    /**
     * The form's categories, in its order: every one but the retired (EMPLOYEE), except for a notice already sent as
     * one, which keeps it (with its picker) as long as it is edited. $stored: the saved notice's category, null for a
     * new notice.
     * @return list<string>
     */
    public static function offered(?string $stored): array
    {
        $stored = $stored !== null ? strtoupper($stored) : null;

        return array_values(array_filter(self::CATEGORIES, static fn (string $code): bool => !in_array($code, self::RETIRED, true) || $code === $stored));
    }

    // ------------------------------------------------------------------ the retention of UPDATE notices (#107)

    /** The shop's Update-notice retention in months (Settings > General: rpos_notice_update_months), 1..24, 6 when not set */
    public static function update_retention_months(?string $value): int
    {
        $months = ctype_digit((string) $value) ? (int) $value : self::UPDATE_RETENTION_MONTHS;

        return max(1, min(24, $months));
    }

    /**
     * The nightly retention (owner, 2026-10-25: "can we add retention policy in the announcement as well. target
     * Update category only. system and memos are permament - so as the warning."; #107): UPDATE notices made before
     * $before go, with their recipients (notice_persons: who it was for, which is also its place on each board). An
     * acknowledgement is the notice's own columns, so it goes with it; the "Acknowledged by" line it wrote on the
     * receiving stays (that is the receiving's). Every other category is never touched, nor a notice without a real
     * date. $chunk at a time, each in its own short transaction, a pause between. Returns the notices deleted.
     */
    public function expire_updates(string $before, int $chunk = self::EXPIRE_CHUNK, int $pause_ms = 20): int
    {
        $total = 0;
        while (($gone = $this->expire_chunk($before, $chunk)) > 0) {
            $total += $gone;
            if ($pause_ms > 0) {
                usleep($pause_ms * 1000);
            }
        }

        return $total;
    }

    /** One chunk of expire_updates: the oldest $limit UPDATE notices made before $before, in one transaction; how many */
    public function expire_chunk(string $before, int $limit = self::EXPIRE_CHUNK): int
    {
        return $this->db->transaction(function (object $db) use ($before, $limit): int {
            // chosen inside the write lock, so a notice edited into another category in the meantime is never taken
            $ids = array_map('intval', array_column($db->select(
                "SELECT notice_id FROM {notices} WHERE category = 'UPDATE' AND created_at >= '1970-01-01' AND created_at < :before ORDER BY notice_id LIMIT " . max(1, $limit),
                ['before' => $before]
            ), 'notice_id'));
            if ($ids === []) {
                return 0;
            }
            $in = implode(',', $ids);
            $db->exec('DELETE FROM {notice_persons} WHERE notice_id IN (' . $in . ')');

            return $db->exec("DELETE FROM {notices} WHERE category = 'UPDATE' AND notice_id IN (" . $in . ')');
        });
    }

    /** The receiving a notice's title links to (data-receiving-id="123"), 0 when none */
    public static function receiving_id(string $title): int
    {
        return preg_match('/data-receiving-id="(\d+)"/', $title, $m) ? (int) $m[1] : 0;
    }
}
