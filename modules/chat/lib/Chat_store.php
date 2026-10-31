<?php
/**
 * Staff chat (owner, 2026-10-23: scope "Notice Board live + staff chat"; #32): conversations between two employees
 * (direct) and one channel per branch (every employee holding a sales or items permission on that stock location, the
 * same people a location's notice goes to). Messages are plain text; every write is one Db::transaction() and sends
 * the live event (core/Events) to the conversation's people, each with their own badge numbers.
 *
 * Who may read and write: a direct conversation's two people; a branch channel's people (checked on the server for
 * every read and write, never taken from the request). Deleted employees are in none.
 * Unit-tested: tests/LiveMessagingTest.php.
 */
final class Chat_store
{
    public const MAX_LENGTH = 1000;
    public const PAGE = 30;
    /** the retention when the shop has not set one (#50) */
    public const RETENTION_MONTHS = 6;
    /** the most people one message may mention (#69) */
    public const MAX_PEOPLE = 10;
    /**
     * "@everyone" in a branch's channel (owner, 2026-10-25: "wheres the mention to everyone???"): the picker's person 0,
     * every one of the branch's people is mentioned (no MAX_PEOPLE), kept as one row per person plus this one
     */
    public const EVERYONE = 0;
    public const EVERYONE_NAME = 'everyone';

    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    // ------------------------------------------------------------------ who

    /**
     * @return list<int> the employees (not deleted) of a branch channel; never Radiance support (#124, core/Support:
     * it holds every branch but is not one of the shop's people, so it is not mentioned nor sent the channel's news)
     */
    public function location_people(int $location_id): array
    {
        return array_map('intval', array_column($this->db->select(
            'SELECT g.person_id FROM {grants} g JOIN {permissions} perm ON g.permission_id = perm.permission_id'
            . ' JOIN {employees} e ON e.person_id = g.person_id JOIN {people} pp ON pp.person_id = g.person_id'
            . " WHERE perm.module_id IN ('sales', 'items') AND perm.location_id = :loc AND e.deleted = 0" . Radiance\Support::not_sql($this->db, 'e.person_id') . ' GROUP BY g.person_id ORDER BY g.person_id',
            ['loc' => $location_id]
        ), 'person_id'));
    }

    /** @return array<int, string> the person's branches (location id => name), in location order */
    public function locations(int $person_id): array
    {
        $out = [];
        foreach ($this->db->select('SELECT location_id, location_name FROM {stock_locations} WHERE location_id IN (' . Radiance\Badges::LOCATIONS_SQL . ') ORDER BY location_id', ['me' => $person_id]) as $row) {
            $out[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $out;
    }

    /** @return array<int, string> every other employee (not deleted, not Radiance support: #124), id => name, by first name */
    public function people(int $person_id): array
    {
        $out = [];
        foreach ($this->db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id'
            . ' WHERE e.deleted = 0 AND e.person_id <> :me' . Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.first_name, p.last_name, e.person_id', ['me' => $person_id]) as $row) {
            $out[(int) $row['person_id']] = trim($row['first_name'] . ' ' . $row['last_name']);
        }

        return $out;
    }

    /** @return list<int> who a conversation is for (empty: no such conversation) */
    public function members(array $thread): array
    {
        if ($thread['kind'] === 'direct') {
            return [(int) $thread['person_low'], (int) $thread['person_high']];
        }

        return $this->location_people((int) $thread['location_id']);
    }

    /**
     * Who the person may mention in a conversation (#69): its other people (not deleted, not Radiance support: #124),
     * id => name, by first name
     * @return array<int, string>
     */
    public function mentionable(array $thread, int $me): array
    {
        $members = array_values(array_diff($this->members($thread), [$me]));
        if ($members === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id'
            . ' WHERE e.deleted = 0 AND e.person_id IN (' . implode(',', array_map('intval', $members)) . ')' . Radiance\Support::not_sql($this->db, 'e.person_id') . ' ORDER BY p.first_name, p.last_name, e.person_id') as $row) {
            $name = trim($row['first_name'] . ' ' . $row['last_name']);
            if ($name !== '') {
                $out[(int) $row['person_id']] = $name;
            }
        }

        return $out;
    }

    public function is_member(array $thread, int $person_id): bool
    {
        if ($thread['kind'] === 'direct') {
            return in_array($person_id, [(int) $thread['person_low'], (int) $thread['person_high']], true);
        }

        return array_key_exists((int) $thread['location_id'], $this->locations($person_id));
    }

    // ------------------------------------------------------------------ conversations

    public function thread(int $thread_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_chat_threads} WHERE thread_id = :id', ['id' => $thread_id]);
    }

    /** The direct conversation of two employees, made the first time; null when the other is not an employee */
    public function direct(int $me, int $other, string $now): ?array
    {
        if ($me === $other || !array_key_exists($other, $this->people($me))) {
            return null;
        }
        [$low, $high] = $me < $other ? [$me, $other] : [$other, $me];
        $find = fn (): ?array => $this->db->row("SELECT * FROM {rpos_chat_threads} WHERE kind = 'direct' AND person_low = :low AND person_high = :high", ['low' => $low, 'high' => $high]);

        return $find() ?? $this->db->transaction(function (object $db) use ($find, $low, $high, $now): ?array {
            if ($find() === null) {
                $db->insert('rpos_chat_threads', ['kind' => 'direct', 'person_low' => $low, 'person_high' => $high, 'created_at' => $now]);
            }

            return $find();
        });
    }

    /** A branch's channel, made the first time; null when the person does not hold that branch */
    public function branch(int $me, int $location_id, string $now): ?array
    {
        if (!array_key_exists($location_id, $this->locations($me))) {
            return null;
        }
        $find = fn (): ?array => $this->db->row("SELECT * FROM {rpos_chat_threads} WHERE kind = 'location' AND location_id = :loc", ['loc' => $location_id]);

        return $find() ?? $this->db->transaction(function (object $db) use ($find, $location_id, $now): ?array {
            if ($find() === null) {
                $db->insert('rpos_chat_threads', ['kind' => 'location', 'location_id' => $location_id, 'created_at' => $now]);
            }

            return $find();
        });
    }

    /**
     * The person's conversations for the list: their branches first (in location order, made or not), then their
     * direct ones, the latest first; each with its title, the last message and the unread count
     * @return list<array{key: string, thread_id: int, kind: string, location_id: int, other_id: int, title: string, last_body: string, last_at: ?string, last_mine: bool, unread: int, mentioned: bool}>
     */
    public function list(int $me): array
    {
        $since = date('Y-m-d H:i:s', time() - Radiance\Badges::CHAT_DAYS * 86400);
        $unread = [];
        // thread by thread from the read mark on (as Badges::chat: the same rows, never every message kept)
        foreach ($this->db->select('SELECT m.thread_id, COUNT(*) AS n FROM {rpos_chat_threads} t LEFT JOIN {rpos_chat_reads} r ON r.thread_id = t.thread_id AND r.person_id = :me'
            . ' CROSS JOIN {rpos_chat_messages} m ON m.thread_id = t.thread_id AND m.message_id > COALESCE(r.message_id, 0)'
            . ' WHERE m.person_id <> :me AND m.created_at >= :since GROUP BY m.thread_id', ['me' => $me, 'since' => $since]) as $row) {
            $unread[(int) $row['thread_id']] = (int) $row['n'];
        }
        // the conversations where someone mentioned the person in a message they have not read (#69)
        $mentioned = array_flip(array_map('intval', array_column($this->db->select('SELECT DISTINCT m.thread_id FROM {rpos_chat_people} x JOIN {rpos_chat_messages} m ON m.message_id = x.message_id'
            . ' LEFT JOIN {rpos_chat_reads} r ON r.thread_id = m.thread_id AND r.person_id = :me'
            . ' WHERE x.person_id = :me AND m.message_id > COALESCE(r.message_id, 0) AND m.created_at >= :since', ['me' => $me, 'since' => $since]), 'thread_id')));
        $last = static fn (array $t): array => ['last_body' => (string) ($t['body'] ?? '') !== '' ? (string) $t['body'] : ($t['last_file'] !== null ? self::files_label([['kind' => (string) $t['last_kind'], 'name' => (string) $t['last_file']]])
                : ($t['last_mention'] !== null ? '🔗 ' . $t['last_mention'] : '')),
            'last_at' => $t['last_message_at'] ?? null, 'last_mine' => (int) ($t['author'] ?? 0) === $me];
        $file_cols = ', (SELECT f.name FROM {rpos_chat_files} f WHERE f.message_id = t.last_message_id ORDER BY f.file_id LIMIT 1) AS last_file'
            . ', (SELECT f.kind FROM {rpos_chat_files} f WHERE f.message_id = t.last_message_id ORDER BY f.file_id LIMIT 1) AS last_kind'
            . ', (SELECT x.label FROM {rpos_chat_mentions} x WHERE x.message_id = t.last_message_id ORDER BY x.mention_id LIMIT 1) AS last_mention';
        $out = [];
        $branches = [];
        foreach ($this->db->select('SELECT t.*, m.body, m.person_id AS author' . $file_cols . " FROM {rpos_chat_threads} t LEFT JOIN {rpos_chat_messages} m ON m.message_id = t.last_message_id WHERE t.kind = 'location'") as $t) {
            $branches[(int) $t['location_id']] = $t;
        }
        foreach ($this->locations($me) as $location_id => $name) {
            $t = $branches[$location_id] ?? null;
            $out[] = ['key' => 'b' . $location_id, 'thread_id' => $t ? (int) $t['thread_id'] : 0, 'kind' => 'location', 'location_id' => $location_id, 'other_id' => 0,
                'title' => $name, 'unread' => $t ? ($unread[(int) $t['thread_id']] ?? 0) : 0, 'mentioned' => $t !== null && isset($mentioned[(int) $t['thread_id']])] + ($t ? $last($t) : ['last_body' => '', 'last_at' => null, 'last_mine' => false]);
        }
        foreach ($this->db->select('SELECT t.*, m.body, m.person_id AS author, p.first_name, p.last_name, e.deleted' . $file_cols . ' FROM {rpos_chat_threads} t'
            . ' LEFT JOIN {rpos_chat_messages} m ON m.message_id = t.last_message_id'
            . ' JOIN {people} p ON p.person_id = CASE WHEN t.person_low = :me THEN t.person_high ELSE t.person_low END'
            . ' LEFT JOIN {employees} e ON e.person_id = p.person_id'
            . " WHERE t.kind = 'direct' AND (t.person_low = :me OR t.person_high = :me) AND t.last_message_id > 0"
            . ' ORDER BY t.last_message_id DESC', ['me' => $me]) as $t) {
            $other = (int) $t['person_low'] === $me ? (int) $t['person_high'] : (int) $t['person_low'];
            $out[] = ['key' => 'd' . $other, 'thread_id' => (int) $t['thread_id'], 'kind' => 'direct', 'location_id' => 0, 'other_id' => $other,
                'title' => trim($t['first_name'] . ' ' . $t['last_name']), 'unread' => $unread[(int) $t['thread_id']] ?? 0, 'mentioned' => isset($mentioned[(int) $t['thread_id']])] + $last($t);
        }

        return $out;
    }

    /** A conversation's title for one person: the branch's name, or the other person's name */
    public function title(array $thread, int $me): string
    {
        if ($thread['kind'] === 'location') {
            return (string) $this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :id', ['id' => (int) $thread['location_id']]);
        }
        $other = (int) $thread['person_low'] === $me ? (int) $thread['person_high'] : (int) $thread['person_low'];
        $p = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $other]);

        return $p ? trim($p['first_name'] . ' ' . $p['last_name']) : '';
    }

    // ------------------------------------------------------------------ messages

    /**
     * One page of a conversation, oldest first: the latest PAGE (or the PAGE before $before), or everything after $after
     * @return list<array{message_id: int, person_id: int, name: string, body: string, created_at: string, files: list<array>, mentions: list<array>, people: array<int, string>}>
     */
    public function messages(int $thread_id, ?int $before = null, ?int $after = null): array
    {
        $where = 'm.thread_id = :thread';
        $params = ['thread' => $thread_id];
        if ($after !== null) {
            $where .= ' AND m.message_id > :after';
            $params['after'] = $after;
        } elseif ($before !== null) {
            $where .= ' AND m.message_id < :before';
            $params['before'] = $before;
        }
        $rows = $this->db->select('SELECT m.message_id, m.person_id, m.body, m.created_at, p.first_name, p.last_name FROM {rpos_chat_messages} m'
            . ' LEFT JOIN {people} p ON p.person_id = m.person_id WHERE ' . $where
            . ' ORDER BY m.message_id ' . ($after !== null ? 'ASC LIMIT 200' : 'DESC LIMIT ' . self::PAGE), $params);
        if ($after === null) {
            $rows = array_reverse($rows);
        }

        $ids = array_map(static fn (array $r): int => (int) $r['message_id'], $rows);
        $files = $this->files_of($ids);
        $mentions = $this->mentions_of($ids);
        $people = $this->people_of($ids);

        return array_map(static fn (array $r): array => ['message_id' => (int) $r['message_id'], 'person_id' => (int) $r['person_id'],
            'name' => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), 'body' => (string) $r['body'], 'created_at' => (string) $r['created_at'],
            'files' => $files[(int) $r['message_id']] ?? [], 'mentions' => $mentions[(int) $r['message_id']] ?? [], 'people' => $people[(int) $r['message_id']] ?? []], $rows);
    }

    /**
     * The records mentioned in these messages, in the order they were added
     * @param list<int> $message_ids
     * @return array<int, list<array{kind: string, ref_id: int, label: string, sub: string}>>
     */
    private function mentions_of(array $message_ids): array
    {
        if ($message_ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT message_id, kind, ref_id, label, sub FROM {rpos_chat_mentions} WHERE message_id IN ('
            . implode(',', array_map('intval', $message_ids)) . ') ORDER BY mention_id') as $m) {
            $out[(int) $m['message_id']][] = ['kind' => (string) $m['kind'], 'ref_id' => (int) $m['ref_id'], 'label' => (string) $m['label'], 'sub' => (string) $m['sub']];
        }

        return $out;
    }

    /**
     * The people mentioned in these messages (#69): message id => [person id => the name as sent]
     * @param list<int> $message_ids
     * @return array<int, array<int, string>>
     */
    private function people_of(array $message_ids): array
    {
        if ($message_ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT message_id, person_id, label FROM {rpos_chat_people} WHERE message_id IN (' . implode(',', array_map('intval', $message_ids)) . ') ORDER BY message_id, person_id') as $x) {
            $out[(int) $x['message_id']][(int) $x['person_id']] = (string) $x['label'];
        }

        return $out;
    }

    /**
     * The people of a message's text that it mentions (#69): of $ids (asked for by the writer's box), those who are
     * mentionable here and whose "@Name" is in the text; each once, at most MAX_PEOPLE. In a branch's channel
     * ($everyone) "@everyone" picked and in the text names all of them: [EVERYONE => 'everyone'] + every person.
     * @param list<int> $ids
     * @param array<int, string> $mentionable Chat_store::mentionable()
     * @return array<int, string> person id => name
     */
    public static function mentioned(string $body, array $ids, array $mentionable, bool $everyone = false): array
    {
        $ids = array_unique(array_map('intval', $ids));
        if ($everyone && $mentionable !== [] && in_array(self::EVERYONE, $ids, true)
            && preg_match('/(?<![\p{L}\p{N}@])@' . self::EVERYONE_NAME . '(?![\p{L}\p{N}])/iu', $body) === 1) {
            return [self::EVERYONE => self::EVERYONE_NAME] + $mentionable;
        }
        $out = [];
        foreach ($ids as $id) {
            $name = $mentionable[$id] ?? null;
            if ($name !== null && count($out) < self::MAX_PEOPLE && preg_match('/(?<![\p{L}\p{N}@])@' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $body) === 1) {
                $out[$id] = $name;
            }
        }

        return $out;
    }

    /**
     * The files of these messages, in the order they were sent
     * @param list<int> $message_ids
     * @return array<int, list<array{file_id: int, kind: string, name: string, mime: string, size: int, width: ?int, height: ?int, thumb: bool}>>
     */
    private function files_of(array $message_ids): array
    {
        if ($message_ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT file_id, message_id, kind, name, mime, size, width, height, thumb FROM {rpos_chat_files} WHERE message_id IN ('
            . implode(',', array_map('intval', $message_ids)) . ') ORDER BY file_id') as $f) {
            $out[(int) $f['message_id']][] = ['file_id' => (int) $f['file_id'], 'kind' => (string) $f['kind'], 'name' => (string) $f['name'], 'mime' => (string) $f['mime'],
                'size' => (int) $f['size'], 'width' => $f['width'] !== null ? (int) $f['width'] : null, 'height' => $f['height'] !== null ? (int) $f['height'] : null, 'thumb' => $f['thumb'] !== null];
        }

        return $out;
    }

    /** One kept file with its conversation (chat/file/<id>), or null */
    public function file(int $file_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_chat_files} WHERE file_id = :id', ['id' => $file_id]);
    }

    /** The message right before $message_id (the day line and the name above the next ones), or null */
    public function one_before(int $thread_id, int $message_id): ?array
    {
        $r = $this->db->row('SELECT message_id, person_id, created_at FROM {rpos_chat_messages} WHERE thread_id = :thread AND message_id < :id ORDER BY message_id DESC LIMIT 1',
            ['thread' => $thread_id, 'id' => $message_id]);

        return $r === null ? null : ['message_id' => (int) $r['message_id'], 'person_id' => (int) $r['person_id'], 'created_at' => (string) $r['created_at']];
    }

    /** Is there a message before $message_id in the conversation (the "earlier messages" button) */
    public function has_before(int $thread_id, int $message_id): bool
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM {rpos_chat_messages} WHERE thread_id = :thread AND message_id < :id', ['thread' => $thread_id, 'id' => $message_id]) > 0;
    }

    /** The text as it is kept: line ends made \n, spaces at the ends removed; '' when there is nothing to send */
    public static function clean(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        // control characters out (not the emoji joiners and other format characters a phone keyboard types)
        $body = (string) preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u', '', $body);

        return trim($body);
    }

    /**
     * Send a message (one transaction): kept, the conversation's last message moved on, read by its writer, and the
     * live "chat" event to every person of the conversation (the writer too: their other tabs and devices)
     * @param list<array{kind: string, name: string, path: string, thumb: ?string, mime: string, size: int, width: ?int, height: ?int}> $files
     *   kept by Chat_files (the caller removes them again when this does not save)
     * @param list<array{kind: string, ref_id: int, label: string, sub: string}> $mentions checked by Chat_mentions::resolve
     * @param list<int> $people the co-workers the writer picked after "@" (#69); kept only those of the conversation
     *   whose "@Name" the text has (Chat_store::mentioned), and told in the live event ("mentioned")
     * @return array{message_id: int}|string the new message, or why not: 'empty', 'too_long', 'not_member'
     */
    public function send(array $thread, int $me, string $body, string $now, array $files = [], array $mentions = [], array $people = []): array|string
    {
        $body = self::clean($body);
        if ($body === '' && $files === [] && $mentions === []) {
            return 'empty';
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            return 'too_long';
        }

        return $this->db->transaction(function (object $db) use ($thread, $me, $body, $now, $files, $mentions, $people): array|string {
            if (!$this->is_member($thread, $me)) {
                return 'not_member';
            }
            $id = $db->insert('rpos_chat_messages', ['thread_id' => (int) $thread['thread_id'], 'person_id' => $me, 'body' => $body, 'created_at' => $now]);
            foreach ($files as $f) {
                $db->insert('rpos_chat_files', ['message_id' => $id, 'thread_id' => (int) $thread['thread_id'], 'kind' => $f['kind'], 'name' => $f['name'], 'path' => $f['path'],
                    'thumb' => $f['thumb'], 'mime' => $f['mime'], 'size' => $f['size'], 'width' => $f['width'], 'height' => $f['height'], 'created_at' => $now]);
            }
            foreach ($mentions as $m) {
                $db->insert('rpos_chat_mentions', ['message_id' => $id, 'kind' => $m['kind'], 'ref_id' => $m['ref_id'], 'label' => $m['label'], 'sub' => $m['sub']]);
            }
            $named = $people !== [] ? self::mentioned($body, $people, $this->mentionable($thread, $me), $thread['kind'] === 'location') : [];
            foreach ($named as $person_id => $label) {
                $db->insert('rpos_chat_people', ['message_id' => $id, 'person_id' => $person_id, 'label' => $label]);
            }
            $db->update('rpos_chat_threads', ['last_message_id' => $id, 'last_message_at' => $now], 'thread_id = :id', ['id' => (int) $thread['thread_id']]);
            $this->read_up_to((int) $thread['thread_id'], $me, $id);
            $sender = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $me]) ?? ['first_name' => '', 'last_name' => ''];
            $name = trim($sender['first_name'] . ' ' . $sender['last_name']);
            $preview = mb_strlen($body) > 140 ? rtrim(mb_substr($body, 0, 139)) . '…' : $body;
            if ($preview === '' && $files !== []) {
                $preview = self::files_label($files);
            } elseif ($preview === '' && $mentions !== []) {
                $preview = '🔗 ' . implode(', ', array_column($mentions, 'label'));
            }
            $branch = $thread['kind'] === 'location' ? $this->title($thread, $me) : '';
            Radiance\Events::emit_with_badges($db, $this->members($thread), 'chat', ['thread_id' => (int) $thread['thread_id'], 'message_id' => $id,
                'from' => $me, 'name' => $name, 'body' => $preview, 'kind' => $thread['kind'], 'branch' => $branch, 'files' => count($files), 'mentioned' => array_values(array_filter(array_keys($named)))], $now);
            // the phone alert (#175): a branch's channel only to the people @mentioned (@everyone: all of them), a
            // conversation to everyone in it; the name and the first line (owner, 2026-10-31)
            $to = $thread['kind'] === 'location' ? array_values(array_filter(array_keys($named))) : $this->members($thread);
            $line = trim((string) strtok($body, "\n"));
            \Radiance\Push::add($db, array_diff($to, [$me]), 'chat', static fn (string $l): array => [
                $branch !== '' ? \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_chat_title_branch', $name, $branch) : $name,
                $line !== '' ? $line : ($files !== [] ? \Radiance\Lang::in($l, 'rpos_push', 'rpos_push_chat_files') : $preview),
            ], '', 'chat-' . (int) $thread['thread_id'], $now);

            return ['message_id' => $id];
        });
    }

    /** "📷 Photo", "📷 3 photos", "📎 price list.xlsx", "📎 2 files": a message's files in a list or a toast */
    public static function files_label(array $files): string
    {
        $images = count(array_filter($files, static fn (array $f): bool => ($f['kind'] ?? '') === 'image'));
        if ($images === count($files)) {
            return '📷 ' . ($images === 1 ? Radiance\Lang::line('rpos_chat_photo') : Radiance\Lang::line('rpos_chat_photos', (string) $images));
        }

        return '📎 ' . (count($files) === 1 ? (string) $files[0]['name'] : Radiance\Lang::line('rpos_chat_files', (string) count($files)));
    }

    /**
     * The retention (owner, 2026-10-24: "add retention on the messaging ... 6 months"; #50): messages written before
     * $before go, with their files (from the folder after each batch is committed, so a failed delete keeps them);
     * the conversations they leave point at their newest message left. 200 at a time, a short pause between (a
     * cashier's sale never waits long). Returns the messages deleted.
     */
    public function expire(string $before, Chat_files $files, int $pause_ms = 20): int
    {
        $total = 0;
        while (true) {
            $ids = array_map('intval', array_column($this->db->select('SELECT message_id FROM {rpos_chat_messages} WHERE created_at < :before ORDER BY message_id LIMIT 200', ['before' => $before]), 'message_id'));
            if ($ids === []) {
                break;
            }
            $in = implode(',', $ids);
            $doomed = $this->db->select('SELECT path, thumb FROM {rpos_chat_files} WHERE message_id IN (' . $in . ')');
            $this->db->transaction(function (object $db) use ($in): void {
                $db->exec('DELETE FROM {rpos_chat_files} WHERE message_id IN (' . $in . ')');
                $db->exec('DELETE FROM {rpos_chat_mentions} WHERE message_id IN (' . $in . ')');
                $db->exec('DELETE FROM {rpos_chat_people} WHERE message_id IN (' . $in . ')');
                $db->exec('DELETE FROM {rpos_chat_messages} WHERE message_id IN (' . $in . ')');
            });
            $files->remove($doomed);
            $total += count($ids);
            if ($pause_ms > 0) {
                usleep($pause_ms * 1000);
            }
        }
        if ($total > 0) {
            $this->db->exec('UPDATE {rpos_chat_threads} AS t SET'
                . ' last_message_id = COALESCE((SELECT MAX(m.message_id) FROM {rpos_chat_messages} m WHERE m.thread_id = t.thread_id), 0),'
                . ' last_message_at = (SELECT m.created_at FROM {rpos_chat_messages} m WHERE m.thread_id = t.thread_id ORDER BY m.message_id DESC LIMIT 1)'
                . ' WHERE t.last_message_id > 0 AND t.last_message_id NOT IN (SELECT message_id FROM {rpos_chat_messages})');
        }

        return $total;
    }

    /** The shop's chat retention in months (Settings: rpos_chat_retention_months), 1..24, 6 when not set */
    public static function retention_months(?string $value): int
    {
        $months = ctype_digit((string) $value) ? (int) $value : self::RETENTION_MONTHS;

        return max(1, min(24, $months));
    }

    /** The person has read the conversation up to $message_id (never moves back); returns whether it moved */
    public function read_up_to(int $thread_id, int $me, int $message_id): bool
    {
        return $this->db->exec('INSERT INTO {rpos_chat_reads} (thread_id, person_id, message_id) VALUES (:thread, :me, :id)'
            . ' ON CONFLICT (thread_id, person_id) DO UPDATE SET message_id = excluded.message_id WHERE excluded.message_id > message_id',
            ['thread' => $thread_id, 'me' => $me, 'id' => $message_id]) > 0;
    }
}
