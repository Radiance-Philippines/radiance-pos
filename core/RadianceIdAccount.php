<?php
namespace Radiance;

/**
 * Radiance ID writes first, IAM P3a (radiance-pos #366; radianceph docs/IAM.md §API (P3) 5, §4.5; PR #138). At a shop retired in
 * effect, every change to what Radiance ID keeps (a new person, a username, a password, the name or email, the new-password
 * state, a deletion) goes to Radiance ID BEFORE the shop writes anything, one person a call (POST iam/accounts/change, 5 s,
 * never retried while the person waits). The caller's order, in each place that changes an account:
 *   1. its own checks as today;
 *   2. plan(): the changes built in memory with RadianceIdOutbox::diff on a snapshot that takes the marker as the hash (never
 *      written to the outbox);
 *   3. a new person: the people row reserved alone in its own short transaction (Employee_store);
 *   4. first(): the call. NO shop transaction is open while it waits (a sale never waits behind a network call);
 *   5. a signed ok: ONE local transaction makes the change as today, with the marker (`!radiance-id`, hash_version 0) for a
 *      password, nothing to the outbox, and land(): the answer's entry into the cache;
 *   6. anything else (refused, no answer, unsigned, skipped, a username another person has): nothing is written, a reserved row
 *      is deleted again, `change_wait` counted: RadianceIdAccountRefused ("try again in a minute", or the form's own username
 *      words). What Radiance ID doesn't keep (jobs, grants, language, phone) never waits: no call when plan() has no changes.
 * 3 failures in a row skip Radiance ID for 60 seconds (shared with the sign-in check, core/RadianceIdDecide): the call isn't made.
 * Never a password, hash or sealed value in a log, a count or an exception. Tests: tests/RadianceIdAccountTest.php.
 */
final class RadianceIdAccount
{
    /** Whether this shop's changes go to Radiance ID first: its file is retired (never the demo) */
    public static function active(object $db): bool
    {
        return RadianceIdCache::is_retired($db);
    }

    /**
     * What a retired shop's employees row holds in place of a password
     * @return array{password: string, hash_version: int}
     */
    public static function marker(): array
    {
        return ['password' => RadianceIdCache::MARKER, 'hash_version' => 0];
    }

    /**
     * The changes for a person, built in memory (§API (P3) 5 step 2): the person's row as it is (or $base for a new person),
     * with $set over it, diffed with RadianceIdOutbox::diff on snapshots that take the marker as the hash. Nothing is written
     * @param array<string, mixed> $set employees/people/auth columns: username, password + hash_version (a NEW hash), first_name,
     *   last_name, email, deleted, new_password_due, new_password_declined
     * @param array<string, mixed>|null $base the row of a person who is not in employees yet
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    public static function plan(object $db, int $person_id, array $set, int $now, ?array $base = null): array
    {
        $raw = RadianceIdOutbox::raw($db, $person_id);
        $before = $raw === null ? null : RadianceIdOutbox::person($raw, null, true);
        $after_raw = array_replace($raw ?? ($base ?? ['deleted' => 0]), $set, ['person_id' => $person_id]);
        if (isset($set['password']) && $set['password'] !== RadianceIdCache::MARKER) {
            // a password set, as Passkeys::password_changed keeps it, answers what was asked of the person
            $after_raw['password_at'] = date('Y-m-d H:i:s', $now);
            $after_raw['new_password_due'] = null;
            $after_raw['new_password_declined'] = null;
        }
        $after = RadianceIdOutbox::person($after_raw, null, true);

        return RadianceIdOutbox::diff($before, $after);
    }

    /**
     * The changes sent first (§API (P3) 5 steps 4 and 6): one call, at most 10 changes. Returns Radiance ID's answered entry
     * (to be put in the cache by land(), in the caller's transaction), or null when there is nothing to send
     * @param list<array{0: string, 1: array<string, mixed>}> $changes plan()'s
     * @return array<string, mixed>|null
     * @throws RadianceIdAccountRefused nothing was changed anywhere
     */
    public static function first(object $db, int $person_id, array $changes, ?int $by, string $via, int $now): ?array
    {
        if ($changes === []) {
            return null;
        }
        $pdo = $db->pdo();
        $prefix = RadianceIdDecide::prefix();
        $wait = static function (string $reason = 'later', bool $unanswered = false) use ($db): never {
            try {
                RadianceIdCache::count($db, 'change_wait');
            } catch (\Throwable) {
                // counting never breaks the answer
            }
            throw new RadianceIdAccountRefused($reason, 0, $unanswered);
        };
        $state = RadianceIdDecide::state($pdo, $prefix);
        if ($state !== null && (int) $state['skip_until'] > $now) {
            $wait(); // Radiance ID is skipped: the change waits at once
        }
        $slug = RadianceIdCompare::shop();
        $epoch = RadianceIdEpoch::read($pdo, $prefix);
        $pair = RadianceIdCache::seal_pair();
        if ($slug === null || $slug === 'demo' || $epoch === null || $pair === null || !RadianceId::ready()) {
            $wait();
        }
        $list = [];
        foreach (array_slice($changes, 0, 10) as [$type, $fields]) {
            $list[] = ['type' => $type] + $fields;
        }
        $body = json_encode([
            'v' => 1, 'shop' => $slug, 'epoch' => $epoch, 'seal_key' => RadianceIdCache::seal_id($pair), 'person' => $person_id, 'changes' => $list,
            'by' => $by !== null && $by > 0 ? $by : null, 'via' => in_array($via, ['web', 'windows', 'android', 'tool', 'restore', 'undo'], true) ? $via : 'web', 'at' => $now,
            'knows' => RadianceId::KNOWS,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $list = [];
        $reply = RadianceId::post('account', $body, $now);
        $body = '';
        $data = $reply['answer'];
        RadianceIdCache::learn_step($db, $data['step'] ?? null, $now);
        $entry = $data['entry'] ?? null;
        if ($reply['ok'] && is_array($entry) && RadianceIdCache::entry_ok($entry) && (int) $entry['person'] === $person_id && is_string($entry['secret_sealed'] ?? null)) {
            RadianceIdDecide::succeeded($pdo, $prefix, RadianceIdDecide::RETIRED, $now);
            $entry['_cache_seq'] = is_int($data['cache_seq'] ?? null) ? $data['cache_seq'] : null;

            return $entry;
        }
        $error = (string) ($reply['error'] ?? 'unknown');
        if ($error === 'username_taken') {
            throw new RadianceIdAccountRefused('username_taken');
        }
        if (in_array($error, ['unreachable', 'untrusted', 'not_set_up', 'unknown'], true) || $reply['status'] >= 500 || $reply['ok']) {
            RadianceIdDecide::failed($pdo, $prefix, $now);
        }
        if ($error === 'epoch_changed') {
            RadianceIdOutbox::send_soon($db); // a pull first (a retired shop's pull takes the new epoch), then the person tries again
        }
        // NO ANSWER (timeout, refused, 5xx, unsigned, badly signed): Radiance ID may have committed (amendment H): the caller of a `made`
        // queues an undo
        $wait('later', in_array($error, ['unreachable', 'untrusted'], true) || (int) $reply['status'] >= 500);
    }

    /**
     * A `made` whose answer was lost (amendment H1): the reserved person's id is released here, but Radiance ID may hold the account, so
     * `deleted` for that person (via undo) waits in the shop file until iam-send has sent it and Radiance ID acknowledged it
     */
    public static function queue_undo(object $db, int $person_id, string $username, int $now): void
    {
        if (RadianceIdCache::has($db, 'rpos_iam_cache_undo') && $person_id > 0) {
            $db->exec('INSERT OR IGNORE INTO {rpos_iam_cache_undo} (person_id, username, at, tries) VALUES (:p, :u, :at, 0)', ['p' => $person_id, 'u' => mb_strtolower(trim($username)), 'at' => $now]);
        }
    }

    /** Whether an undo for this username (any case) is still waiting (amendment H3: a username_taken then means "try again in a minute") */
    public static function undo_pending(object $db, string $username): bool
    {
        return RadianceIdCache::has($db, 'rpos_iam_cache_undo') && (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache_undo} WHERE username = :u', ['u' => mb_strtolower(trim($username))]) > 0;
    }

    /**
     * The undos sent, oldest first (iam-send's minute cron, for a retired shop): `deleted` for the person, via undo. A 200 or a 409
     * `unknown_person` acknowledges it (the row goes); anything else keeps it for the next run. Counts only
     * @return array{sent: int, left: int}
     */
    public static function send_undos(object $db, int $now): array
    {
        $sent = 0;
        if (!RadianceIdCache::has($db, 'rpos_iam_cache_undo')) {
            return ['sent' => 0, 'left' => 0];
        }
        $pdo = $db->pdo();
        $prefix = RadianceIdDecide::prefix();
        foreach ($db->select('SELECT person_id FROM {rpos_iam_cache_undo} ORDER BY at, person_id LIMIT 50') as $row) {
            $state = RadianceIdDecide::state($pdo, $prefix);
            $slug = RadianceIdCompare::shop();
            $epoch = RadianceIdEpoch::read($pdo, $prefix);
            $pair = RadianceIdCache::seal_pair();
            if (($state !== null && (int) $state['skip_until'] > $now) || $slug === null || $slug === 'demo' || $epoch === null || $pair === null || !RadianceId::ready()) {
                break;
            }
            $db->exec('UPDATE {rpos_iam_cache_undo} SET tries = tries + 1 WHERE person_id = :p', ['p' => (int) $row['person_id']]);
            $body = json_encode(['v' => 1, 'shop' => $slug, 'epoch' => $epoch, 'seal_key' => RadianceIdCache::seal_id($pair), 'person' => (int) $row['person_id'],
                'changes' => [['type' => 'deleted']], 'by' => null, 'via' => 'undo', 'at' => $now, 'knows' => RadianceId::KNOWS], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $reply = RadianceId::post('account', $body, $now);
            if ($reply['ok'] || ($reply['error'] ?? null) === 'unknown_person') {
                $db->exec('DELETE FROM {rpos_iam_cache_undo} WHERE person_id = :p', ['p' => (int) $row['person_id']]);
                $sent++;
            } elseif (in_array($reply['error'] ?? null, ['unreachable', 'untrusted'], true) || (int) $reply['status'] >= 500) {
                RadianceIdDecide::failed($pdo, $prefix, $now);
                break;
            }
        }

        return ['sent' => $sent, 'left' => (int) $db->value('SELECT COUNT(*) FROM {rpos_iam_cache_undo}')];
    }

    /**
     * The answer's entry into the cache, INSIDE the caller's local transaction (no network). Throws RadianceIdAccountRefused when
     * the file stepped back in the meantime (§API (P3) 5 step 5): nothing is written then, the caller's transaction rolls back
     * @param array<string, mixed>|null $entry first()'s
     */
    public static function land(object $db, ?array $entry, int $now): void
    {
        if (!RadianceIdCache::is_retired($db)) {
            throw new RadianceIdAccountRefused('later');
        }
        if ($entry === null) {
            return;
        }
        $home = RadianceId::home();
        $slug = RadianceIdCompare::shop();
        $key = $home !== null && $slug !== null ? RadianceIdCache::read_key($home, $slug) : null;
        $pair = RadianceIdCache::seal_pair();
        $secrets = $pair !== null ? RadianceIdCache::open_sealed($entry['secret_sealed'] ?? null, $pair) : null;
        if ($key === null || $secrets === null) {
            throw new RadianceIdAccountRefused('later');
        }
        $seq = (int) $entry['seq'];
        if (RadianceIdCache::apply_entry($db, $slug, $key, $entry, $secrets, $now)) {
            RadianceIdBans::from_cache($db, (int) $entry['person'], ($entry['banned'] ?? false) === true, $now); // IAM Ban: the list follows the entry
        }
        $state = RadianceIdCache::state($db);
        // nothing between the cursor and this entry: the cursor moves with it
        if ($state !== null && (int) $state['cursor'] === $seq - 1 && ($entry['_cache_seq'] ?? null) === $seq) {
            RadianceIdCache::put($db, ['cursor' => $seq]);
        }
    }

    /** After the change is made: a pull in the background when Radiance ID's entry numbers are ahead of the cursor */
    public static function afterwards(object $db, ?array $entry): void
    {
        $state = RadianceIdCache::state($db);
        if (is_array($entry) && is_int($entry['_cache_seq'] ?? null) && $state !== null && (int) $entry['_cache_seq'] > (int) $state['cursor']) {
            RadianceIdOutbox::send_soon($db);
        }
    }

    /**
     * One person's account written first and then locally, for the callers that change just a password or the new-password state:
     * $local runs INSIDE one transaction after Radiance ID said ok (it gets the columns to write for a password, the marker at a
     * retired shop). Returns nothing; throws RadianceIdAccountRefused
     * @param array<string, mixed> $set plan()'s $set
     */
    public static function change(object $db, int $person_id, array $set, int $now, ?int $by, string $via, callable $local): void
    {
        $entry = self::first($db, $person_id, self::plan($db, $person_id, $set, $now), $by, $via, $now);
        $db->transaction(static function (object $db) use ($entry, $now, $local): void {
            self::land($db, $entry, $now);
            $local($db);
        });
        self::afterwards($db, $entry);
    }
}
